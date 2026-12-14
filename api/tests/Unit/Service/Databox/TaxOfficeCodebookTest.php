<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Databox;

use MyInvoice\Service\Databox\DataboxId;
use MyInvoice\Service\Databox\TaxOfficeCodebook;
use PHPUnit\Framework\TestCase;

final class TaxOfficeCodebookTest extends TestCase
{
    public function testEveryBoxIdPassesTheOfficialCheckDigit(): void
    {
        foreach (TaxOfficeCodebook::all() as $cUfo => $office) {
            self::assertTrue(DataboxId::isValid($office['box_id']), "c_ufo {$cUfo} ({$office['name']}): {$office['box_id']} fails the Luhn mod 32 check");
        }
        self::assertTrue(DataboxId::isValid('p9iwj4f'), 'GFR box');
        foreach (TaxOfficeCodebook::territorialWorkplaces() as $number => $workplace) {
            self::assertTrue(DataboxId::isValid($workplace['box_id']), "{$number} ({$workplace['name']}): {$workplace['box_id']} fails the Luhn mod 32 check");
        }
    }

    public function testTerritorialWorkplacesBelongToTheirOffice(): void
    {
        $workplaces = TaxOfficeCodebook::territorialWorkplaces();
        self::assertCount(98, $workplaces);
        self::assertCount(count($workplaces), array_unique(array_column($workplaces, 'box_id')), 'no box ID is shared by two workplaces');
        self::assertSame([], array_intersect(array_column($workplaces, 'box_id'), array_column(TaxOfficeCodebook::all(), 'box_id')));
        foreach ($workplaces as $workplace) {
            self::assertMatchesRegularExpression('/^Územní pracoviště .+ \((Finanční úřad pro .+)\)$/u', $workplace['name']);
        }
        self::assertSame('Územní pracoviště v Opavě (Finanční úřad pro Moravskoslezský kraj)', $workplaces[3216]['name']);
        self::assertSame('Územní pracoviště pro Prahu 1 (Finanční úřad pro hlavní město Prahu)', $workplaces[2001]['name']);
    }

    public function testCoversAllRegionalOfficesAndTheSpecialisedOffice(): void
    {
        $all = TaxOfficeCodebook::all();
        self::assertCount(15, $all);
        foreach (range(451, 464) as $code) {
            self::assertArrayHasKey((string) $code, $all);
            self::assertStringStartsWith('Finanční úřad pro ', $all[(string) $code]['name']);
        }
        self::assertSame('Specializovaný finanční úřad', $all['13']['name']);
        self::assertCount(15, array_unique(array_column($all, 'box_id')), 'no box ID is shared by two offices');
    }

    public function testLookupByTheCUfoTheApplicationStores(): void
    {
        self::assertSame('7nyn2d9', TaxOfficeCodebook::forUfo('451')['box_id'] ?? null);
        self::assertSame('qdhny4c', TaxOfficeCodebook::forUfo('461')['box_id'] ?? null);
        self::assertSame('7cs8cge', TaxOfficeCodebook::forUfo('13')['box_id'] ?? null);
        self::assertSame('7cs8cge', TaxOfficeCodebook::forUfo('013')['box_id'] ?? null, 'leading zeros are tolerated');
        self::assertSame('Finanční úřad pro Jihomoravský kraj', TaxOfficeCodebook::forUfo(' 461 ')['name']);
    }

    public function testUnknownCodesGiveNoRecipient(): void
    {
        self::assertNull(TaxOfficeCodebook::forUfo('999')['box_id'] ?? null);
        self::assertNull(TaxOfficeCodebook::forUfo('')['box_id'] ?? null);
        self::assertNull(TaxOfficeCodebook::forUfo(null)['box_id'] ?? null);
        self::assertNull(TaxOfficeCodebook::forUfo('551'), 'the pre-2013 Financni reditelstvi is gone');
    }

    public function testRecognisesTaxOfficeBoxesIncludingTheGeneralDirectorate(): void
    {
        self::assertTrue(TaxOfficeCodebook::isTaxOfficeBox('7nyn2d9'));
        self::assertTrue(TaxOfficeCodebook::isTaxOfficeBox('7NYN2D9'));
        self::assertTrue(TaxOfficeCodebook::isTaxOfficeBox('p9iwj4f'));
        self::assertTrue(TaxOfficeCodebook::isTaxOfficeBox('uu3n6vx'), 'a territorial workplace');
        self::assertSame('Územní pracoviště v Opavě (Finanční úřad pro Moravskoslezský kraj)', TaxOfficeCodebook::nameForBox('UU3N6VX'));
        self::assertFalse(TaxOfficeCodebook::isTaxOfficeBox('tpbxbx7'));
        self::assertFalse(TaxOfficeCodebook::isTaxOfficeBox(null));
    }
}
