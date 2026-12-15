<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

use Webklex\PHPIMAP\ClientManager;

final class WebklexImapMailboxClient implements ImapMailboxClientInterface
{
    public function __construct(private readonly EmailNoticeTextNormalizer $normalizer) {}

    public function latest(array $settings, int $limit): array
    {
        $client = $this->client($settings);
        $client->connect();
        try {
            $out = [];
            foreach ($this->newest($client, $settings, $limit, true) as $message) {
                $out[] = $this->toNoticeMessage($message, $settings);
            }
            return $out;
        } finally {
            $client->disconnect();
        }
    }

    public function latestWithBodies(array $settings, int $limit, \Closure $wantsBody, int $maxBytes): array
    {
        $client = $this->client($settings);
        $client->connect();
        try {
            $messages = $this->newest($client, $settings, $limit, false);
            $wanted = array_filter($messages, static fn (object $m): bool => $wantsBody(trim((string) $m->getMessageId()) ?: null));
            $sizes = $wanted === [] ? [] : $client->getConnection()
                ->sizes(array_map(static fn (object $m): int => (int) $m->getUid(), array_values($wanted)))
                ->validatedData();

            $out = [];
            $total = 0;
            // Oldest first, so that the e-mails over the limit get their turn in the next call; smaller ones after them still fit.
            foreach (array_reverse($messages, true) as $key => $message) {
                $uid = (int) $message->getUid();
                $size = (int) ($sizes[$uid] ?? 0);
                $body = '';
                if (isset($wanted[$key]) && $size <= $maxBytes) {
                    if ($total + $size > $maxBytes) {
                        continue;
                    }
                    $total += $size;
                    $body = $this->rawBody($client, $uid);
                }
                $out[] = $this->noticeMessage($message, $settings, $body);
            }
            return array_reverse($out);
        } finally {
            $client->disconnect();
        }
    }

    /**
     * The newest e-mails of the folder, newest first, none of them marked as seen.
     *
     * @param array<string,mixed> $settings
     * @return array<int|string,object>
     */
    private function newest(\Webklex\PHPIMAP\Client $client, array $settings, int $limit, bool $withBody): array
    {
        return $this->folder($client, $settings)->query()
            ->all()
            ->leaveUnread()
            ->setFetchBody($withBody)
            ->fetchOrderDesc()
            ->limit(max(1, $limit))
            ->get()
            ->all();
    }

    /** The undecoded body, read without marking the e-mail seen. Never silently empty: the caller would take the e-mail for read. */
    private function rawBody(\Webklex\PHPIMAP\Client $client, int $uid): string
    {
        // A second item makes the library return the answer by item name; the server answers BODY.PEEK[TEXT] as BODY[TEXT].
        $answer = $client->getConnection()->fetch(['BODY.PEEK[TEXT]', 'RFC822.SIZE'], [$uid])->validatedData();
        $body = $answer[$uid]['BODY[TEXT]'] ?? null;
        if (!is_string($body)) {
            throw new \RuntimeException('Poštovní server nevrátil obsah e-mailu.');
        }
        return $body;
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function toNoticeMessage(object $message, array $settings): BankEmailNoticeMessage
    {
        $html = (string) $message->getHTMLBody();
        $text = (string) $message->getTextBody();
        $rawBody = method_exists($message, 'getRawBody') ? (string) $message->getRawBody() : ($html !== '' ? $html : $text);
        $body = $text !== '' ? $text : ($html !== '' ? $html : $rawBody);
        return $this->noticeMessage($message, $settings, $rawBody, $this->normalizer->normalize($body));
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function noticeMessage(object $message, array $settings, string $rawBody, string $text = ''): BankEmailNoticeMessage
    {
        return new BankEmailNoticeMessage(
            uid: (int) $message->getUid() ?: null,
            messageId: trim((string) $message->getMessageId()) ?: null,
            date: $this->messageDate($message),
            sender: MimeHeaderDecoder::decode((string) $message->getFrom()),
            subject: MimeHeaderDecoder::decode((string) $message->getSubject()),
            text: $text,
            raw: $rawBody,
            authResults: $this->authenticationResults($message),
            allowForwarded: (bool) ($settings['allow_forwarded'] ?? false),
            forwardedFrom: trim((string) ($settings['forwarded_from'] ?? '')),
            // Together with $rawBody this is the message DKIM hashes; only needed when authenticity is required.
            rawHeader: !empty($settings['require_email_auth']) && method_exists($message, 'getRawBody')
                ? $this->rawHeaderBlock($message)
                : '',
        );
    }

    public function test(array $settings): array
    {
        try {
            $client = $this->client($settings);
            $client->connect();
            $folders = [];
            foreach ($client->getFolders(false) as $folder) {
                $folders[] = (string) $folder->path;
            }
            $client->disconnect();
            return ['ok' => true, 'message' => 'IMAP připojení je funkční.', 'folders' => $folders];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function postProcess(array $settings, BankEmailNoticeMessage $message, string $kind): ?string
    {
        $action = (string) ($settings[$kind . '_action'] ?? 'none');
        if ($action === 'none' || $message->uid === null) {
            return null;
        }

        try {
            $client = $this->client($settings);
            $client->connect();
            $folder = $this->folder($client, $settings);
            $imapMessage = $folder->query()->leaveUnread()->getMessageByUid($message->uid);
            if ($action === 'mark_seen' && $kind === 'success') {
                $imapMessage->setFlag('Seen');
            } elseif ($action === 'add_flag') {
                $flag = (string) ($settings[$kind . '_flag'] ?? '');
                if ($flag !== '') {
                    $imapMessage->setFlag($flag);
                }
            } elseif ($action === 'move') {
                $target = (string) ($settings[$kind . '_move_folder'] ?? '');
                if ($target !== '') {
                    $imapMessage->move($target);
                }
            }
            $client->disconnect();
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function client(array $settings): \Webklex\PHPIMAP\Client
    {
        if (!class_exists(ClientManager::class)) {
            throw new \RuntimeException('Knihovna webklex/php-imap není nainstalovaná.');
        }
        $manager = new ClientManager([
            'default' => 'default',
            'accounts' => [],
            'options' => [
                'fetch' => \Webklex\PHPIMAP\IMAP::FT_PEEK,
                'sequence' => \Webklex\PHPIMAP\IMAP::ST_UID,
                'fetch_body' => true,
                'fetch_flags' => true,
                'message_key' => 'uid',
                'fetch_order' => 'desc',
                'rfc822' => true,
                'soft_fail' => true,
            ],
        ]);
        return $manager->make([
            'host' => (string) ($settings['host'] ?? ''),
            'port' => (int) ($settings['port'] ?? 993),
            'protocol' => 'imap',
            'encryption' => ($settings['encryption'] ?? 'ssl') === 'none' ? false : (string) ($settings['encryption'] ?? 'ssl'),
            'validate_cert' => (bool) ($settings['validate_cert'] ?? true),
            'username' => (string) ($settings['username'] ?? ''),
            'password' => (string) ($settings['password'] ?? ''),
            'authentication' => null,
            'rfc' => 'RFC822',
            'timeout' => 30,
            'extensions' => [],
        ]);
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function folder(\Webklex\PHPIMAP\Client $client, array $settings): \Webklex\PHPIMAP\Folder
    {
        $path = trim((string) ($settings['folder'] ?? 'INBOX')) ?: 'INBOX';
        $folder = $client->getFolderByPath($path, false, true);
        if ($folder !== null) {
            return $folder;
        }

        $available = [];
        foreach ($client->getFolders(false, null, true) as $candidate) {
            $available[] = (string) $candidate->path;
            if ((string) $candidate->full_name === $path || (string) $candidate->name === $path) {
                return $candidate;
            }
        }

        throw new \RuntimeException(
            'IMAP složka nebyla nalezena: ' . $path
            . ($available !== [] ? '. Dostupné složky: ' . implode(', ', $available) : '.')
        );
    }

    /**
     * Extracts the Authentication-Results header values from the raw message headers.
     * Order in the raw block = top to bottom = newest hop (the receiving server) first.
     *
     * @return list<string>
     */
    private function authenticationResults(object $message): array
    {
        $raw = $this->rawHeaderBlock($message);
        if (trim($raw) === '') {
            return [];
        }
        // The header may be folded over several lines (a continuation starts with a space/tab).
        if (preg_match_all('/^Authentication-Results:[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $raw, $m) < 1) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $value) {
            $value = trim((string) preg_replace('/\s+/', ' ', $value));
            if ($value !== '') {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * The header block exactly as the server sent it (IMAP `RFC822.HEADER`, including the blank
     * separator line). Webklex keeps it as an untouched literal, unlike the decoded accessors.
     */
    private function rawHeaderBlock(object $message): string
    {
        try {
            $header = $message->getHeader();
            return is_object($header) && isset($header->raw) ? (string) $header->raw : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function messageDate(object $message): ?\DateTimeImmutable
    {
        try {
            $date = $message->getDate();
            if (is_object($date) && method_exists($date, 'toDate')) {
                $dt = $date->toDate();
                if ($dt instanceof \DateTimeInterface) {
                    return \DateTimeImmutable::createFromInterface($dt);
                }
            }
            $text = trim((string) $date);
            return $text !== '' ? new \DateTimeImmutable($text) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
