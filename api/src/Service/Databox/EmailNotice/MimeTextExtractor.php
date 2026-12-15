<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

/**
 * Pulls the readable text parts out of a raw RFC 5322 message.
 *
 * Needed because the notification e-mails of the data box system are `multipart/signed` (S/MIME) around a
 * `multipart/mixed` with a lone quoted-printable `text/html` part: IMAP libraries report no body for that structure.
 */
final class MimeTextExtractor
{
    private const MAX_BYTES = 2_097_152;

    /**
     * @param string $rawHeader header block of the message exactly as received (carries the top-level Content-Type)
     * @param string $rawBody undecoded body exactly as received
     * @return array{html:?string, text:?string} the first text/html and the first text/plain part, decoded to UTF-8
     */
    public static function extract(string $rawHeader, string $rawBody): array
    {
        $found = ['html' => null, 'text' => null];
        foreach (MimeTree::leaves($rawHeader, $rawBody, self::MAX_BYTES) as $part) {
            $slot = match ($part->type) {
                'text/html' => 'html',
                'text/plain' => 'text',
                default => null,
            };
            if ($slot === null || $found[$slot] !== null) {
                continue;
            }
            $text = $part->text();
            if (trim($text) !== '') {
                $found[$slot] = $text;
            }
        }
        return $found;
    }
}
