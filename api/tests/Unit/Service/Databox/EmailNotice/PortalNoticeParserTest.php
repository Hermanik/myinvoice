<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Databox\EmailNotice;

use MyInvoice\Service\Databox\EmailNotice\PortalNoticeParse;
use MyInvoice\Service\Databox\EmailNotice\PortalNoticeParser;
use MyInvoice\Tests\Support\Databox\DatovkaNoticeFixtures;
use MyInvoice\Tests\Support\Databox\PortalNoticeFixtures as F;
use PHPUnit\Framework\TestCase;

/** Reading the e-mails of the citizen portal. Synthetic data only. */
final class PortalNoticeParserTest extends TestCase
{
    private function parse(string $raw): PortalNoticeParse
    {
        return (new PortalNoticeParser())->parse(...DatovkaNoticeFixtures::split($raw));
    }

    public function testReadsTheBoxTheSignedDateAndTheFiles(): void
    {
        $binary = random_bytes(5000) . "\r\n--not a boundary\r\n";
        $notice = $this->parse(F::raw([
            'box' => 'abc1234', 'date' => '9 Nov 2026 09:00:01 +0000',
            'files' => ['rozhodnuti_1.pdf' => $binary, 'DŮLEŽITÉ OZNÁMENÍ.html' => '<p>x</p>', 'Pruvodni dopis.pdf' => ''],
        ]))->notice;

        self::assertNotNull($notice);
        self::assertSame('abc1234', $notice->boxId);
        self::assertSame('2026-11-09T09:00:01+00:00', $notice->sentAt->format('c'));
        self::assertSame(['rozhodnuti_1.pdf', 'DŮLEŽITÉ OZNÁMENÍ.html', 'Pruvodni dopis.pdf'], array_column($notice->files, 'name'));
        self::assertSame([$binary, '<p>x</p>', ''], array_column($notice->files, 'bytes'));
    }

    public function testTheSameEmailIsRecognisedWhateverItsMessageIdAndTransport(): void
    {
        $options = ['message_id' => '<1@example.invalid>', 'boundary' => '--boundary_1_fixed'];
        $raw = F::raw($options);
        $hash = $this->parse($raw)->notice?->contentHash;

        self::assertNotNull($hash);
        self::assertSame($hash, $this->parse(F::raw(['message_id' => '<2@example.invalid>'] + $options))->notice?->contentHash);
        self::assertSame($hash, $this->parse($raw . "\r\n\r\n")->notice?->contentHash, 'blank lines at the end are not signed either');
        self::assertNotSame($hash, $this->parse(F::raw(['boundary' => '--boundary_2_other'] + $options))->notice?->contentHash, 'the same files sent for another message are another e-mail');
        self::assertNotSame($hash, $this->parse(F::raw(['date' => '9 Nov 2026 09:00:02 +0000'] + $options))->notice?->contentHash);
    }

    public function testAnEmailAboutSomethingElseIsIgnored(): void
    {
        $verification = $this->parse("From: portalobcana@portal.gov.cz\r\nDate: 9 Nov 2026 09:00:01 +0000\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nOvěřovací odkaz: https://example.invalid\r\n");

        self::assertNull($verification->notice);
        self::assertFalse($verification->unreadable);
        self::assertSame('portal_other_email', $verification->reason);
        self::assertSame('portal_without_attachments', $this->parse(F::raw(['files' => []]))->reason);
    }

    public function testFilesUnderAnUnknownTextAreReportedNotGuessed(): void
    {
        foreach ([
            'portal_text_not_recognised' => F::raw(['text' => "Dobrý den, v příloze posíláme zprávu pro schránku abc1234.\n"]),
            'portal_date_missing' => str_replace("\r\nTo:", "\r\nDate: 1 Jan 2026 00:00:00 +0000\r\nTo:", F::raw()),
            'portal_too_large' => "Content-Type: multipart/mixed; boundary=b\r\n\r\n" . str_repeat('x', PortalNoticeParser::MAX_BYTES + 1),
        ] as $reason => $raw) {
            $parse = $this->parse($raw);
            self::assertNull($parse->notice, $reason);
            self::assertTrue($parse->unreadable, $reason);
            self::assertSame($reason, $parse->reason);
        }
    }

    public function testABoxNamedInAnAttachmentOrInALaterTextCannotReplaceTheRealOne(): void
    {
        $boundary = '--boundary_1_fixed';
        $fake = "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nDo datové schránky zzz9999 vám přišla nová datová zpráva, kterou naleznete\r\n";
        $raw = str_replace("--{$boundary}--\r\n", $fake . "--{$boundary}--\r\n", F::raw(['box' => 'abc1234', 'boundary' => $boundary]));

        self::assertSame('abc1234', $this->parse($raw)->notice?->boxId);
    }
}
