<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support\Databox;

use MyInvoice\Tests\Support\Dkim\DkimTestSigner;

/**
 * Builds raw "new data message" e-mails of the citizen portal (Portál občana) out of SYNTHETIC data: the structure the
 * real ones have (multipart/mixed with an unquoted boundary, a base64 text part, base64 octet-stream attachments named in
 * Content-Type only), but invented boxes and files.
 */
final class PortalNoticeFixtures
{
    public const ZONE = 'portalsel._domainkey.portal.gov.cz';
    private const SUBJECT = 'Portál občana – notifikace: nová datová zpráva';

    /**
     * An unsigned raw message (CRLF).
     *
     * @param array{box?:string, text?:?string, files?:array<string,string>, from?:string, date?:string, subject?:string, message_id?:string, boundary?:string} $o
     *        `files` maps file names to contents, `text` replaces the whole text part
     */
    public static function raw(array $o = []): string
    {
        $o += [
            'box' => DatovkaNoticeFixtures::RECIPIENT_BOX, 'text' => null, 'files' => ['rozhodnutí.pdf' => '%PDF-1.7 synthetic'],
            'from' => self::word('Portál občana') . ' <portalobcana@portal.gov.cz>', 'date' => '9 Nov 2026 09:00:01 +0000', 'subject' => self::SUBJECT,
            'message_id' => '<' . bin2hex(random_bytes(6)) . '@portal.example.invalid>', 'boundary' => '--boundary_1_' . bin2hex(random_bytes(8)),
        ];
        $text = $o['text'] ?? "Hezký den.\nDo datové schránky {$o['box']} vám přišla nová datová zpráva, kterou naleznete jako přílohu tohoto e-mailu.\n"
            . "Tento e-mail jsme vám zaslali na základě vašeho nastavení v Portálu občana.\n";
        $boundary = $o['boundary'];
        $raw = "Return-Path: <portalobcana@portal.gov.cz>\r\n"
            . "Received: from mail.example.invalid (mail.example.invalid [192.0.2.26])\r\n\tby mx.example.invalid with ESMTP id XYZ\r\n"
            . "MIME-Version: 1.0\r\n"
            . "From: {$o['from']}\r\n"
            . "To: owner@example.cz\r\n"
            . "Date: {$o['date']}\r\n"
            . 'Subject: ' . self::word($o['subject']) . "\r\n"
            . "Content-Type: multipart/mixed;\r\n boundary={$boundary}\r\n"
            . "Message-ID: {$o['message_id']}\r\n"
            . "\r\n\r\n"
            . "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n");
        foreach ($o['files'] as $name => $content) {
            $encoded = preg_match('/[^\x21-\x7E]/', (string) $name) === 1 ? '"' . (preg_match('/[^\x20-\x7E]/', (string) $name) === 1 ? self::word((string) $name) : $name) . '"' : $name;
            $raw .= "--{$boundary}\r\nContent-Type: application/octet-stream; name={$encoded}\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment\r\n\r\n" . chunk_split(base64_encode($content), 76, "\r\n");
        }
        return $raw . "--{$boundary}--\r\n\r\n";
    }

    /** @param array{private:\OpenSSLAsymmetricKey,txt:string} $key */
    public static function signed(string $raw, array $key, string $domain = 'portal.gov.cz'): string
    {
        return DkimTestSigner::sign($raw, [
            'key' => $key['private'], 'domain' => $domain, 'selector' => 'portalsel',
            'canon' => 'relaxed/relaxed', 'headers' => ['from', 'to', 'date', 'subject', 'from'],
        ]);
    }

    private static function word(string $text): string
    {
        return '=?utf-8?B?' . base64_encode($text) . '?=';
    }
}
