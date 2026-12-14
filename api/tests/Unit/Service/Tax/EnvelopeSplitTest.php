<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Tax;

use MyInvoice\Service\Tax\Envelope\EnvelopeSplit;
use PHPUnit\Framework\TestCase;

final class EnvelopeSplitTest extends TestCase
{
    private const SETTINGS = ['tax_rate_low' => 15.0, 'tax_rate_high' => 38.0, 'income_threshold' => 2000000.0];

    public function testAPaymentWithVatPutsTheVatAndAShareOfTheBaseAside(): void
    {
        // Mountain Lift 2027: 120 000 + 21 % VAT.
        $split = EnvelopeSplit::compute(145200.0, 21 / 121, 300000.0, self::SETTINGS);

        self::assertSame(25200, $split['vat']);
        self::assertSame(120000.0, $split['base']);
        self::assertSame(18000, $split['tax']);
        self::assertSame(102000.0, $split['rest']);
        self::assertSame([['base' => 120000.0, 'rate' => 15.0]], $split['parts']);
        self::assertSame(420000.0, $split['income_after']);
    }

    public function testAPaymentWithoutVatAboveTheThresholdUsesTheHighRate(): void
    {
        // A 2026 invoice (non-payer) paid in December 2026, the year's income already past 2 million.
        $split = EnvelopeSplit::compute(100000.0, 0.0, 2249388.0, self::SETTINGS);

        self::assertSame(0, $split['vat']);
        self::assertSame(38000, $split['tax']);
        self::assertSame(62000.0, $split['rest']);
    }

    public function testAPaymentCrossingTheThresholdIsSplitBetweenTheRates(): void
    {
        $split = EnvelopeSplit::compute(100000.0, 0.0, 1960000.0, self::SETTINGS);

        self::assertSame([['base' => 40000.0, 'rate' => 15.0], ['base' => 60000.0, 'rate' => 38.0]], $split['parts']);
        self::assertSame(6000 + 22800, $split['tax']);
    }

    public function testAPartialPaymentCarriesItsShareOfTheVat(): void
    {
        $split = EnvelopeSplit::compute(12100.0, 21 / 121, 0.0, self::SETTINGS);

        self::assertSame(2100, $split['vat']);
        self::assertSame(1500, $split['tax']);
        self::assertSame(8500.0, $split['rest']);
    }

    public function testIncomeExemptFromIncomeTaxCarriesNoTaxAndDoesNotRaiseTheIncome(): void
    {
        $split = EnvelopeSplit::compute(1000.0, 0.0, 5000.0, self::SETTINGS, taxExempt: true);

        self::assertSame(0, $split['tax']);
        self::assertSame([], $split['parts']);
        self::assertSame(5000.0, $split['income_after']);
    }

    public function testAmountsAreRoundedToWholeCrowns(): void
    {
        $split = EnvelopeSplit::compute(1234.56, 21 / 121, 0.0, self::SETTINGS);

        self::assertSame(214, $split['vat']);          // 214.26
        self::assertSame(1020.3, $split['base']);
        self::assertSame(153, $split['tax']);          // 153.05
        self::assertSame(867.56, $split['rest']);
    }
}
