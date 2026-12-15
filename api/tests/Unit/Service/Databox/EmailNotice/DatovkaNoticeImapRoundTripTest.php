<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Databox\EmailNotice;

use MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeMessage;
use MyInvoice\Service\Bank\EmailNotice\Dkim\DkimVerifier;
use MyInvoice\Service\Bank\EmailNotice\EmailAuthenticationVerifier;
use MyInvoice\Service\Bank\EmailNotice\EmailNoticeTextNormalizer;
use MyInvoice\Service\Bank\EmailNotice\WebklexImapMailboxClient;
use MyInvoice\Service\Databox\EmailNotice\DatovkaNoticeAuthenticator;
use MyInvoice\Service\Databox\EmailNotice\DatovkaNoticeParse;
use MyInvoice\Service\Databox\EmailNotice\DatovkaNoticeParser;
use MyInvoice\Tests\Support\Databox\DatovkaNoticeFixtures as F;
use MyInvoice\Tests\Support\Databox\PortalNoticeFixtures;
use MyInvoice\Tests\Support\Dkim\ArrayDkimKeyResolver;
use MyInvoice\Tests\Support\Dkim\DkimTestSigner;
use MyInvoice\Tests\Support\FixedClock;
use MyInvoice\Tests\Support\Imap\FakeImapServer;
use PHPUnit\Framework\TestCase;

/**
 * The real Webklex client against a loopback IMAP server: a notification e-mail of the shape the data box system sends
 * (S/MIME multipart/signed, quoted-printable text/html only) must come out of the mailbox byte for byte, so that the MIME
 * walk and the DKIM check work on what a real mailbox hands over.
 */
final class DatovkaNoticeImapRoundTripTest extends TestCase
{
    public function testTheSignedNoticeSurvivesTheMailboxAndIsReadAndAuthenticated(): void
    {
        $key = DkimTestSigner::rsaKey(2048);
        $raw = F::signed(F::raw(['message_id' => '<rt-1@example.invalid>']), $key);
        $server = new FakeImapServer([5 => $raw]);

        $messages = (new WebklexImapMailboxClient(new EmailNoticeTextNormalizer()))->latest([
            'host' => '127.0.0.1', 'port' => $server->port, 'encryption' => 'none', 'validate_cert' => false,
            'username' => 'user', 'password' => 'secret', 'folder' => 'INBOX', 'require_email_auth' => true,
        ], 10);

        self::assertCount(1, $messages);
        $message = $messages[0];
        self::assertSame($raw, $message->rawHeader . $message->raw, 'the bytes DKIM hashes arrive untouched');
        self::assertSame('Nová datová zpráva pro: Jana Testovací - podnikající fyzická osoba', $message->subject);
        self::assertStringContainsString('notifikace@datovka.gov.cz', $message->sender);

        $parse = (new DatovkaNoticeParser())->parse($message->subject, $message->rawHeader, $message->raw, $message->date);
        self::assertSame(DatovkaNoticeParse::NOTICE, $parse->outcome, $parse->detail);
        self::assertSame(F::DM_ID, $parse->notice?->dmId);
        self::assertSame('Výzva k podání kontrolního hlášení', $parse->notice?->annotation);

        $auth = new DatovkaNoticeAuthenticator(new EmailAuthenticationVerifier(new DkimVerifier(
            new ArrayDkimKeyResolver(['20230317._domainkey.datovka.gov.cz' => [$key['txt']]]),
            new FixedClock('2026-11-09 10:00:00 UTC'),
        )));
        $result = $auth->verify($message->sender, $message->rawHeader, $message->raw);
        self::assertTrue($result->passed(), $result->detail);
        self::assertSame('dkim_local_pass:datovka.gov.cz', $result->detail);
    }

    /** @return array<string,mixed> */
    private static function settings(FakeImapServer $server): array
    {
        return [
            'host' => '127.0.0.1', 'port' => $server->port, 'encryption' => 'none', 'validate_cert' => false,
            'username' => 'user', 'password' => 'secret', 'folder' => 'INBOX', 'require_email_auth' => true,
        ];
    }

    public function testOnlyTheWantedBodiesAreDownloadedAndTheyArriveByteForByte(): void
    {
        $portal = PortalNoticeFixtures::signed(PortalNoticeFixtures::raw(['message_id' => '<rt-3@example.invalid>', 'files' => ['a (b) "c".pdf' => random_bytes(200_000)]]), DkimTestSigner::rsaKey(2048));
        $raws = [
            4 => F::raw(['message_id' => '<rt-1@example.invalid>']),
            5 => str_replace("Message-ID: <rt-2@example.invalid>\r\n", '', F::raw(['message_id' => '<rt-2@example.invalid>'])),
            6 => $portal,
        ];
        $server = new FakeImapServer($raws);
        $asked = [];

        $messages = (new WebklexImapMailboxClient(new EmailNoticeTextNormalizer()))->latestWithBodies(
            self::settings($server),
            10,
            static function (?string $id) use (&$asked): bool {
                $asked[] = $id;
                return $id !== 'rt-1@example.invalid';
            },
            1_000_000,
        );

        self::assertSame(['rt-3@example.invalid', null, 'rt-1@example.invalid'], $asked);
        self::assertSame([6, 5, 4], array_map(static fn (BankEmailNoticeMessage $m): ?int => $m->uid, $messages), 'newest first');
        self::assertSame($raws[6], $messages[0]->rawHeader . $messages[0]->raw);
        self::assertSame($raws[5], $messages[1]->rawHeader . $messages[1]->raw);
        self::assertSame('', $messages[2]->raw);
        self::assertSame('rt-1@example.invalid', $messages[2]->messageId);
        self::assertStringContainsString('notifikace@datovka.gov.cz', $messages[2]->sender);
    }

    public function testLargeEmailsAreLimitedInSizeAndInNumberPerRead(): void
    {
        $mail = static fn (string $id, int $size): string => PortalNoticeFixtures::raw(['message_id' => "<{$id}@example.invalid>", 'files' => ['a.pdf' => str_repeat('a', $size)]]);
        $server = new FakeImapServer([1 => $mail('huge', 90_000), 2 => $mail('first', 30_000), 3 => $mail('second', 30_000), 4 => $mail('third', 30_000), 5 => $mail('notice', 100)]);

        $messages = (new WebklexImapMailboxClient(new EmailNoticeTextNormalizer()))->latestWithBodies(self::settings($server), 10, static fn (): bool => true, 100_000);

        self::assertSame([5, 3, 2, 1], array_map(static fn (BankEmailNoticeMessage $m): ?int => $m->uid, $messages), 'the third one waits for the next read, the small one after it does not');
        self::assertSame('', $messages[3]->raw, 'too large on its own: listed, but not downloaded');
        self::assertNotContains('', array_map(static fn (BankEmailNoticeMessage $m): string => $m->raw, array_slice($messages, 0, 3)));
    }
}
