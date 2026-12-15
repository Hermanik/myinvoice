<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Bank;

use MyInvoice\Service\Bank\EmailNotice\MimeHeaderDecoder;
use PHPUnit\Framework\TestCase;

/**
 * issue #58: the headers of a notice (Subject/From) keep their diacritics whether they arrive as an RFC 2047
 * encoded-word or as raw 8-bit text (windows-1250).
 */
final class MimeHeaderDecoderTest extends TestCase
{
    public function testKeepsValidUtf8LiteralHeader(): void
    {
        // iconv_mime_decode used to take literal text for us-ascii: "SOB" / "Avzo".
        self::assertSame('ČSOB <noreply@csob.cz>', MimeHeaderDecoder::decode('ČSOB <noreply@csob.cz>'));
        self::assertSame('Moje info - Avízo', MimeHeaderDecoder::decode('Moje info - Avízo'));
    }

    public function testRecoversRawWindows1250Header(): void
    {
        $rawSubject = iconv('UTF-8', 'WINDOWS-1250', 'Moje info - Avízo');
        $rawSender = iconv('UTF-8', 'WINDOWS-1250', 'ČSOB') . ' <noreply@csob.cz>';
        self::assertIsString($rawSubject);

        self::assertSame('Moje info - Avízo', MimeHeaderDecoder::decode($rawSubject));
        self::assertSame('ČSOB <noreply@csob.cz>', MimeHeaderDecoder::decode($rawSender));
    }

    public function testDecodesWindows1250EncodedWord(): void
    {
        // =?windows-1250?Q?Moje_info_-_Av=EDzo?=  (í = 0xED)
        $encoded = '=?windows-1250?Q?Moje_info_-_Av=EDzo?=';
        self::assertSame('Moje info - Avízo', MimeHeaderDecoder::decode($encoded));
    }

    public function testJoinsACharacterSplitBetweenTwoEncodedWords(): void
    {
        $text = 'Portál občana – notifikace: nová datová zpráva';
        $cut = (int) strpos($text, 'nová') + 4; // in the middle of the two bytes of "á"
        $b = '=?utf-8?B?' . base64_encode(substr($text, 0, $cut)) . '?= =?utf-8?B?' . base64_encode(substr($text, $cut)) . '?=';
        self::assertSame($text, MimeHeaderDecoder::decode($b));
        self::assertSame('"' . $text . '" <a@example.cz>', MimeHeaderDecoder::decode('"' . $b . '" <a@example.cz>'), 'the text around is kept');

        self::assertSame('Avízo', MimeHeaderDecoder::decode('=?UTF-8?Q?Av=C3?= =?UTF-8?Q?=ADzo?='));
        self::assertSame('Avízo ABC', MimeHeaderDecoder::decode('=?windows-1250?Q?Av=EDzo_?= =?UTF-8?B?QUJD?='), 'words of different charsets stay apart');
    }

    public function testDecodesUtf8EncodedWord(): void
    {
        $encoded = '=?utf-8?B?' . base64_encode('Moje info - Avízo') . '?=';
        self::assertSame('Moje info - Avízo', MimeHeaderDecoder::decode($encoded));
    }

    public function testEmptyHeader(): void
    {
        self::assertSame('', MimeHeaderDecoder::decode(''));
        self::assertSame('', MimeHeaderDecoder::decode('   '));
    }
}
