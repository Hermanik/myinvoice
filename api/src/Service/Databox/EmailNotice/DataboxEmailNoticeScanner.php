<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

use MyInvoice\Repository\BankEmailNoticeRepository;
use MyInvoice\Repository\DataboxEmailNoticeRepository;
use MyInvoice\Repository\DataboxMessageRepository;
use MyInvoice\Repository\DataboxPortalEmailRepository;
use MyInvoice\Repository\DataboxRepository;
use MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeMessage;
use MyInvoice\Service\Bank\EmailNotice\EmailAuthResult;
use MyInvoice\Service\Bank\EmailNotice\ImapMailboxClientInterface;
use MyInvoice\Service\Databox\DeliveryDates;
use MyInvoice\Service\Databox\IsdsEnvironment;
use Psr\Log\LoggerInterface;

/**
 * Watches the data boxes of a supplier through the notification e-mails of the data box system.
 *
 * Reads the latest messages of the configured mailbox folder WITHOUT marking them read, recognises each notice
 * ({@see DatovkaNoticeParser}), proves it genuine ({@see DatovkaNoticeAuthenticator}) and records the announced message in the
 * box named as its recipient. Nothing here logs in to the data box system, so nothing is ever delivered by reading.
 *
 * The folder may also hold the e-mails of the citizen portal with the files of delivered messages
 * ({@see PortalNoticeParser}); their attachments are stored and assigned to the messages
 * ({@see DataboxPortalEmailRepository::assignWaiting()}).
 *
 * Every e-mail is logged once (table databox_email_notices) and then skipped, except the two outcomes that can change
 * by themselves: a notice for a box that has not been added yet, and a notice the parser could not read.
 */
final class DataboxEmailNoticeScanner
{
    /** Latest e-mails examined per run; far more than a notification folder collects between two runs. */
    public const MAX_MESSAGES = 100;
    private const RETRIED_STATUSES = ['unknown_box', 'parse_failed'];

    public function __construct(
        private readonly DataboxEmailNoticeRepository $notices,
        private readonly BankEmailNoticeRepository $imapAccounts,
        private readonly ImapMailboxClientInterface $imap,
        private readonly DatovkaNoticeParser $parser,
        private readonly DatovkaNoticeAuthenticator $authenticator,
        private readonly DataboxRepository $boxes,
        private readonly DataboxMessageRepository $messages,
        private readonly PortalNoticeParser $portalParser,
        private readonly DataboxPortalEmailRepository $portalEmails,
        private readonly DataboxEmailNoticeAlert $alert,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{supplier_id:int, status:string, message:?string, fetched:int, created:int, historical:int, linked:int,
     *               known_skipped:int, ignored:int, rejected:int, unknown_box:int, parse_failed:int, auth_deferred:int,
     *               portal_stored:int, portal_assigned:int, portal_waiting:int, errors:int, alerts_sent:int, alert_errors:int,
     *               details:list<array<string,mixed>>}
     */
    public function scanSupplier(int $supplierId, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $summary = [
            'supplier_id' => $supplierId, 'status' => 'ok', 'message' => null, 'fetched' => 0, 'created' => 0, 'historical' => 0, 'linked' => 0,
            'known_skipped' => 0, 'ignored' => 0, 'rejected' => 0, 'unknown_box' => 0, 'parse_failed' => 0, 'auth_deferred' => 0,
            'portal_stored' => 0, 'portal_assigned' => 0, 'portal_waiting' => 0,
            'errors' => 0, 'alerts_sent' => 0, 'alert_errors' => 0, 'details' => [],
        ];

        $settings = $this->notices->settings($supplierId);
        try {
            $imapSettings = $this->mailboxSettings($supplierId, $settings);
        } catch (\RuntimeException $e) {
            return $this->finish($summary, $now, 'error', $e->getMessage());
        }

        try {
            $messages = $this->imap->latestWithBodies(
                $imapSettings,
                self::MAX_MESSAGES,
                // Without a Message-ID the e-mail is only recognised by its content.
                fn (?string $messageId): bool => $messageId === null || !$this->isDone($this->notices->notice($supplierId, self::messageIdKey($messageId))),
                PortalNoticeParser::MAX_BYTES,
            );
        } catch (\Throwable $e) {
            return $this->finish($summary, $now, 'error', 'Schránku e-mailů se nepodařilo přečíst: ' . $e->getMessage());
        }
        $summary['fetched'] = count($messages);

        // Oldest first, so the messages (and their alerts) are created in the order they arrived.
        foreach (array_reverse($messages) as $message) {
            try {
                $this->process($supplierId, $settings, $message, $now, $summary);
            } catch (\Throwable $e) {
                $summary['errors']++;
                $summary['details'][] = ['status' => 'error', 'reason' => $e->getMessage()];
                $this->logger->warning('Data box notice e-mail could not be processed', ['supplier_id' => $supplierId, 'error' => $e->getMessage()]);
            }
        }

        // Every time, not only after a new e-mail: what was missing may have come from elsewhere (an uploaded ZFO, a later notice).
        $summary['portal_assigned'] = $this->portalEmails->assignWaiting($supplierId);
        $summary['portal_waiting'] = $this->portalEmails->countWaiting($supplierId, $now);

        return $this->finish($summary, $now, 'ok', self::digest($summary));
    }

    /**
     * The IMAP account of the bank notices (with its decrypted password), pointed at the data box folder.
     * A folder with notices of both kinds works as well: each scanner skips what it does not understand.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     * @throws \RuntimeException with a Czech message for the settings page
     */
    private function mailboxSettings(int $supplierId, array $settings): array
    {
        if ($settings['imap_account_id'] === null) {
            throw new \RuntimeException('Není vybraný IMAP účet.');
        }
        $account = $this->imapAccounts->imapAccount($supplierId, $settings['imap_account_id'], true);
        if ($account === null) {
            throw new \RuntimeException('Vybraný IMAP účet už neexistuje.');
        }
        foreach (['host', 'username', 'password'] as $required) {
            if (trim((string) ($account[$required] ?? '')) === '') {
                throw new \RuntimeException("IMAP účet není nakonfigurován: chybí {$required}.");
            }
        }
        // The raw header block is what DKIM hashes; the client only captures it when the authenticity check is on.
        return ['folder' => $settings['folder'], 'require_email_auth' => true] + $account;
    }

    /**
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $summary
     */
    private function process(int $supplierId, array $settings, BankEmailNoticeMessage $message, \DateTimeImmutable $now, array &$summary): void
    {
        $key = self::dedupKey($message);
        if ($this->isDone($this->notices->notice($supplierId, $key))) {
            $summary['known_skipped']++;
            return;
        }

        $log = [
            'supplier_id' => $supplierId, 'imap_account_id' => $settings['imap_account_id'], 'dedup_key' => $key,
            'message_id' => $message->messageId, 'received_at' => $message->date !== null ? self::local($message->date)->format('Y-m-d H:i:s') : null,
        ];
        $note = function (string $status, string $detail, array $more = []) use (&$summary, $log): void {
            $this->notices->recordNotice($log + ['status' => $status, 'detail' => $detail] + $more);
            $summary[$status]++;
            $summary['details'][] = ['status' => $status, 'reason' => $detail] + array_intersect_key($more, ['dm_id' => 1]);
        };

        if ($this->authenticator->claimsPortal($message->sender)) {
            $this->processPortal($supplierId, $message, $note, $summary);
            return;
        }

        $parse = $this->parser->parse($message->subject, $message->rawHeader, $message->raw, $message->date);
        if ($parse->outcome === DatovkaNoticeParse::IGNORED) {
            $note('ignored', $parse->detail);
            return;
        }
        if ($parse->outcome === DatovkaNoticeParse::FAILED) {
            $note('parse_failed', $parse->detail);
            return;
        }
        $notice = $parse->notice;

        $box = $this->boxes->findByBoxId($supplierId, IsdsEnvironment::PRODUCTION, $notice->recipientBoxId);
        if ($box === null) {
            // Nothing is imported or trusted yet; the notice is looked at again once the box has been added.
            $note('unknown_box', 'recipient:' . $notice->recipientBoxId, ['dm_id' => $notice->dmId]);
            return;
        }

        $auth = $this->authenticator->verify($message->sender, $message->rawHeader, $message->raw);
        if (!$auth->passed()) {
            self::refuse($auth, $note, $summary, ['dm_id' => $notice->dmId]);
            return;
        }

        $arrivedAt = self::local($notice->noticedAt ?? $now);
        // A notice whose fiction day is already over is history (the mailbox is read for the first time, or long after the
        // fact): the message is stored as dealt with, so it is neither a dashboard item nor an alert e-mail.
        $historical = DeliveryDates::isFictionOver($arrivedAt, $now);
        $stored = $this->messages->insertFromEmailNotice((int) $box['id'], [
            'dm_id' => $notice->dmId,
            'sender_box_id' => $notice->senderBoxId,
            'sender_name' => $notice->senderName,
            // dmSenderType 0 = issued by the system itself; the e-mail does not tell the type of any other sender.
            'sender_type' => $notice->kind === DatovkaNotice::KIND_SYSTEM ? 0 : null,
            'recipient_box_id' => $notice->recipientBoxId,
            'recipient_name' => $notice->recipientName,
            'annotation' => $notice->annotation,
            'personal_delivery' => $notice->personalDelivery,
            'delivery_time' => $arrivedAt,
        ], $now, $historical);
        $detail = match (true) {
            !$stored['is_new'] => 'already_known',
            $historical => 'historical',
            default => 'created',
        };
        $note('linked', $detail, ['dm_id' => $notice->dmId, 'databox_message_id' => $stored['id']]);
        if (!$stored['is_new']) {
            return;
        }
        $summary['created']++;
        if ($historical) {
            $summary['historical']++;
            return;
        }

        if ($settings['alert_email'] !== null && $settings['alert_email'] !== '') {
            try {
                $this->alert->send((string) $settings['alert_email'], $box, $notice, $stored['id'], $arrivedAt, $stored['is_tax_office']);
                $summary['alerts_sent']++;
            } catch (\Throwable $e) {
                // The message is stored and shows on the dashboard; a mail failure must not stop the scan.
                $summary['alert_errors']++;
                $summary['details'][] = ['status' => 'alert_failed', 'reason' => $e->getMessage()];
                $this->logger->warning('Data box alert e-mail failed', ['supplier_id' => $supplierId, 'dm_id' => $notice->dmId, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * An e-mail of the citizen portal: keep its files. Which message they belong to is decided after the whole folder was read.
     *
     * @param \Closure(string, string, array<string,mixed>=): void $note
     * @param array<string,mixed> $summary
     */
    private function processPortal(int $supplierId, BankEmailNoticeMessage $message, \Closure $note, array &$summary): void
    {
        $parse = $this->portalParser->parse($message->rawHeader, $message->raw);
        $notice = $parse->notice;
        if ($notice === null) {
            $note($parse->unreadable ? 'parse_failed' : 'ignored', $parse->reason);
            return;
        }
        $box = $this->boxes->findByBoxId($supplierId, IsdsEnvironment::PRODUCTION, $notice->boxId);
        if ($box === null) {
            $note('unknown_box', 'recipient:' . $notice->boxId);
            return;
        }
        $auth = $this->authenticator->verifyPortal($message->sender, $message->rawHeader, $message->raw);
        if (!$auth->passed()) {
            self::refuse($auth, $note, $summary);
            return;
        }
        $isNew = $this->portalEmails->store((int) $box['id'], $notice, self::local($notice->sentAt));
        $summary['portal_stored'] += (int) $isNew;
        $note('linked', $isNew ? 'portal_stored' : 'already_known');
    }

    /**
     * An e-mail that did not prove its origin.
     *
     * @param \Closure(string, string, array<string,mixed>=): void $note
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $more
     */
    private static function refuse(EmailAuthResult $auth, \Closure $note, array &$summary, array $more = []): void
    {
        if ($auth->isDeferred()) {
            // Temporary DNS failure: leave no record, so the next run examines the e-mail again instead of rejecting it for good.
            $summary['auth_deferred']++;
            $summary['details'][] = ['status' => 'auth_deferred', 'reason' => $auth->detail];
            return;
        }
        $note('rejected', $auth->detail, $more);
    }

    /** @param array<string,mixed>|null $logged the log row of the e-mail: there is nothing more to do with it */
    private function isDone(?array $logged): bool
    {
        return $logged !== null && !in_array($logged['status'], self::RETRIED_STATUSES, true);
    }

    /** The key a mailbox e-mail is remembered by: its Message-ID, or a hash of the whole e-mail when it has none. */
    private static function dedupKey(BankEmailNoticeMessage $message): string
    {
        $id = trim((string) $message->messageId);
        return $id !== '' ? self::messageIdKey($id) : hash('sha256', 'raw:' . $message->rawHeader . "\r\n" . $message->raw);
    }

    private static function messageIdKey(string $messageId): string
    {
        return hash('sha256', 'id:' . $messageId);
    }

    private static function local(\DateTimeInterface $time): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * @param array<string,mixed> $summary
     * @return array<string,mixed>
     */
    private function finish(array $summary, \DateTimeImmutable $now, string $status, ?string $message): array
    {
        $summary['status'] = $status;
        $summary['message'] = $message;
        $this->notices->updateScanStatus($summary['supplier_id'], $status, $message, $now);
        return $summary;
    }

    /** What a clean-looking scan still wants the owner to know, or null. @param array<string,mixed> $summary */
    private static function digest(array $summary): ?string
    {
        $parts = [];
        foreach ([
            'rejected' => 'odmítnuto pro neplatný podpis',
            'unknown_box' => 'upozornění pro schránku, která není přidaná',
            'parse_failed' => 'nečitelných upozornění',
            'errors' => 'chyb zpracování',
            'alert_errors' => 'neodeslaných e-mailových upozornění',
            'portal_waiting' => 'e-mailů z Portálu občana, u kterých není jasné, ke které zprávě patří',
        ] as $key => $label) {
            if ($summary[$key] > 0) {
                $parts[] = "{$label}: {$summary[$key]}";
            }
        }
        return $parts === [] ? null : ucfirst(implode(', ', $parts)) . '.';
    }
}
