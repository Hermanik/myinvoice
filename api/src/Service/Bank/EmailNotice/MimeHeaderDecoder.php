<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

/**
 * Decodes the MIME headers of a notice (Subject, From, attachment names) to UTF-8 (issue #58).
 *
 * Both standard functions have a blind spot that used to lose diacritics:
 *  - `iconv_mime_decode(…, 'UTF-8')` decodes windows-1250 encoded-words as well, but takes a NON-encoded (literal)
 *    8-bit / UTF-8 text in the header for us-ascii and drops its high bytes: "ČSOB" and "Avízo" lose their accents
 *    ("SOB" / "Avzo") although they are valid UTF-8.
 *  - `mb_decode_mimeheader()` keeps literal text, but cannot decode a windows-1250 encoded-word (mbstring does not
 *    know that charset in this build).
 *
 * So a header with an RFC 2047 encoded-word (`=?charset?B/Q?…?=`) goes to `iconv_mime_decode` (which respects the named
 * charset including windows-1250); anything else is literal text that EmailCharsetNormalizer only converts
 * (windows-1250 -> UTF-8) WITHOUT dropping bytes.
 */
final class MimeHeaderDecoder
{
    public static function decode(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '=?') && function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode(self::joinEncodedWords($value), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($decoded) && trim($decoded) !== '') {
                return EmailCharsetNormalizer::toUtf8(trim($decoded));
            }
        }

        return EmailCharsetNormalizer::toUtf8($value);
    }

    /**
     * Joins neighbouring encoded-words of the same charset and encoding into one. Some mailers (.NET, so also the citizen
     * portal) cut a long text by bytes and split a multi-byte character between two words, which RFC 2047 forbids and
     * `iconv_mime_decode` refuses.
     */
    private static function joinEncodedWords(string $value): string
    {
        return preg_replace_callback(
            '/=\?([^?\s]+)\?([BQ])\?[^?\s]*\?=(?:\s+=\?\1\?\2\?[^?\s]*\?=)+/i',
            static function (array $run): string {
                preg_match_all('/=\?[^?\s]+\?[BQ]\?([^?\s]*)\?=/i', $run[0], $words);
                $text = strtoupper($run[2]) === 'B'
                    ? base64_encode(implode('', array_map('base64_decode', $words[1])))
                    : implode('', $words[1]);
                return "=?{$run[1]}?{$run[2]}?{$text}?=";
            },
            $value,
        ) ?? $value;
    }
}
