<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

/**
 * Walks the MIME tree of a raw RFC 5322 message.
 *
 * The application reads the undecoded message itself instead of the parts an IMAP library reports: libraries give no body
 * for the S/MIME structure of the data box notices, and only these bytes are what the DKIM signature covers. Hostile
 * input is bounded (size, depth, number of parts) and never throws.
 */
final class MimeTree
{
    private const MAX_DEPTH = 8;
    private const MAX_PARTS = 64;

    /** @var list<MimePart> */
    private array $leaves = [];
    private int $parts = 0;

    private function __construct() {}

    /**
     * @param string $rawHeader header block of the message exactly as received (carries the top-level Content-Type)
     * @param string $rawBody undecoded body exactly as received
     * @param int $maxBytes a larger body is not examined
     * @return list<MimePart> the parts that are not multiparts, in document order
     */
    public static function leaves(string $rawHeader, string $rawBody, int $maxBytes): array
    {
        $self = new self();
        if (strlen($rawBody) <= $maxBytes) {
            try {
                $self->walk($rawHeader, $rawBody, 0);
            } catch (\Throwable) {
                // a malformed message simply yields what was found so far
            }
        }
        return $self->leaves;
    }

    private function walk(string $headerBlock, string $body, int $depth): void
    {
        if ($depth > self::MAX_DEPTH || ++$this->parts > self::MAX_PARTS) {
            return;
        }
        $headers = self::headers($headerBlock);
        [$type, $params] = self::structured($headers['content-type'] ?? 'text/plain');

        if (str_starts_with($type, 'multipart/')) {
            $boundary = $params['boundary'] ?? '';
            if ($boundary === '') {
                return;
            }
            foreach (self::splitMultipart($body, $boundary) as $part) {
                [$partHeader, $partBody] = self::splitEntity($part);
                $this->walk($partHeader, $partBody, $depth + 1);
            }
            return;
        }

        if ($depth > 0 && str_starts_with($type, 'text/')) {
            $body = str_replace("\r\n", "\n", $body);
        }
        $this->leaves[] = new MimePart($type, $params, strtolower(trim($headers['content-transfer-encoding'] ?? '7bit')), $body);
    }

    /**
     * Header fields by lower-case name, folded values unfolded; when a name repeats, the first one wins.
     *
     * @return array<string,string>
     */
    private static function headers(string $block): array
    {
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $block) ?? $block;
        $out = [];
        foreach (preg_split('/\r?\n/', $unfolded) ?: [] as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $out[$name] ??= trim(substr($line, $colon + 1));
        }
        return $out;
    }

    /** @return array{0:string, 1:array<string,string>} lower-case media type and its parameters */
    private static function structured(string $value): array
    {
        $type = strtolower(trim(explode(';', $value, 2)[0]));
        $params = [];
        if (preg_match_all('/;\s*([A-Za-z0-9_.-]+)\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]*))/', $value, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $p) {
                $params[strtolower($p[1])] ??= ($p[2] ?? '') !== '' ? stripcslashes($p[2]) : ($p[3] ?? '');
            }
        }
        return [$type === '' ? 'text/plain' : $type, $params];
    }

    /** @return array{0:string, 1:string} header block and body of one entity */
    private static function splitEntity(string $entity): array
    {
        if (preg_match('/\A\r?\n/', $entity, $m) === 1) {
            return ['', substr($entity, strlen($m[0]))]; // no header fields at all
        }
        if (preg_match('/\r?\n\r?\n/', $entity, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [$entity, ''];
        }
        return [substr($entity, 0, $m[0][1]), substr($entity, $m[0][1] + strlen($m[0][0]))];
    }

    /**
     * The body parts between the boundary delimiter lines. Preamble and epilogue are dropped. Works with offsets only:
     * an e-mail with attachments has hundreds of thousands of lines.
     *
     * @return list<string>
     */
    private static function splitMultipart(string $body, string $boundary): array
    {
        preg_match_all('/^--' . preg_quote($boundary, '/') . '(--)?[ \t]*\r?$/m', $body, $delimiters, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $parts = [];
        $start = null;
        foreach ($delimiters as $delimiter) {
            [$line, $offset] = $delimiter[0];
            if ($start !== null) {
                // The line break before a delimiter belongs to the delimiter, not to the part.
                $parts[] = (string) preg_replace('/\r?\n\z/', '', substr($body, $start, max(0, $offset - $start)));
            }
            $start = $offset + strlen($line) + 1;
            if (isset($delimiter[1])) {
                $start = null;
                break;
            }
        }
        if ($start !== null && $start < strlen($body)) {
            $parts[] = substr($body, $start); // cut off before the closing delimiter
        }
        return $parts;
    }
}
