<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

use MyInvoice\Service\Bank\EmailNotice\EmailCharsetNormalizer;
use MyInvoice\Service\Bank\EmailNotice\MimeHeaderDecoder;

/** One leaf of the MIME tree of an e-mail (a text or an attachment), still encoded as it travelled. */
final readonly class MimePart
{
    /**
     * @param string $type lower-case media type
     * @param array<string,string> $params Content-Type parameters by lower-case name
     * @param string $encoding lower-case Content-Transfer-Encoding
     */
    public function __construct(
        public string $type,
        private array $params,
        private string $encoding,
        private string $raw,
    ) {}

    public function bytes(): string
    {
        return match ($this->encoding) {
            'quoted-printable' => quoted_printable_decode($this->raw),
            'base64' => (string) base64_decode($this->raw),
            default => $this->raw,
        };
    }

    /** The decoded part as UTF-8 text. */
    public function text(): string
    {
        $text = $this->bytes();
        $charset = strtolower(trim($this->params['charset'] ?? 'utf-8'));
        if ($charset !== '' && !in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
            if (is_string($converted)) {
                return $converted;
            }
        }
        return EmailCharsetNormalizer::toUtf8($text);
    }

    /** The file name of an attachment, '' when it has none. */
    public function name(): string
    {
        return MimeHeaderDecoder::decode($this->params['name'] ?? '');
    }
}
