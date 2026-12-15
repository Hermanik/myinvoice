<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

use MyInvoice\Service\Bank\EmailNotice\Dkim\DkimCanonicalizer;
use MyInvoice\Service\Bank\EmailNotice\Dkim\DkimMessage;

/**
 * Reads the "new data message" e-mail of the citizen portal (Portál občana - Nastavení - Notifikace), which carries the
 * files of a DELIVERED data message as attachments. It is a `multipart/mixed` with one text part first:
 *
 *   Do datové schránky abc1234 vám přišla nová datová zpráva, kterou naleznete jako přílohu tohoto e-mailu.
 *
 * and one `application/octet-stream` part per file. It says neither the number nor the subject of the message.
 *
 * Only what the DKIM signature covers is used: the body (box ID, files) and the Date header. The portal sends other
 * e-mails from the same address (verification of an address); they are ignored and their content is never kept.
 */
final class PortalNoticeParser
{
    /** Largest e-mail examined: an ordinary data message has at most 20 MB of files, encoded a third more. */
    public const MAX_BYTES = 29_360_128;
    private const SENTENCE = '/^Do datové schránky ([a-z0-9]{7}) vám přišla nová datová zpráva\b/imu';

    /**
     * @param string $rawHeader header block as received
     * @param string $rawBody undecoded body as received
     */
    public function parse(string $rawHeader, string $rawBody): PortalNoticeParse
    {
        if ($rawBody === '' || strlen($rawBody) > self::MAX_BYTES) {
            return PortalNoticeParse::failed('portal_too_large');
        }
        $leaves = MimeTree::leaves($rawHeader, $rawBody, self::MAX_BYTES);
        $text = array_shift($leaves);
        if ($text === null || $text->type !== 'text/plain' || preg_match(self::SENTENCE, $text->text(), $m) !== 1) {
            // Files under an unknown text are most likely a message notice with a changed wording: that has to be noticed.
            return $leaves === [] ? PortalNoticeParse::ignored('portal_other_email') : PortalNoticeParse::failed('portal_text_not_recognised');
        }
        $sentAt = self::signedDate($rawHeader);
        if ($sentAt === null) {
            return PortalNoticeParse::failed('portal_date_missing');
        }

        $files = [];
        foreach ($leaves as $i => $part) {
            $name = $part->name();
            $files[] = ['name' => $name !== '' ? $name : 'priloha-' . ($i + 1), 'bytes' => $part->bytes()];
        }
        if ($files === []) {
            return PortalNoticeParse::ignored('portal_without_attachments');
        }
        return PortalNoticeParse::notice(new PortalNotice(
            strtolower($m[1]),
            $sentAt,
            $files,
            hash('sha256', $sentAt->format('U') . "\n" . DkimCanonicalizer::body($rawBody, DkimCanonicalizer::RELAXED)),
        ));
    }

    /** The only Date header. With a second one it would be unclear which of them the signature covers. */
    private static function signedDate(string $rawHeader): ?\DateTimeImmutable
    {
        try {
            $headers = DkimMessage::fromParts($rawHeader, '');
            $dates = $headers->indicesNamed('date');
            $date = count($dates) === 1 ? trim($headers->headerValue($dates[0])) : '';
            return $date !== '' ? new \DateTimeImmutable($date) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
