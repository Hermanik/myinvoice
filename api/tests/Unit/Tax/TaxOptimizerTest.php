<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax;

use MyInvoice\Service\Tax\TaxConstants;
use MyInvoice\Service\Tax\TaxOptimizer;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests of the tax engine. The expected values are computed by hand from the STATUTORY constants of 2025
 * (verified against Finanční správa / ČSSZ / VZP), so the tests pin both the computation and the constants. Key
 * point: the health assessment base is 50 % of the profit (NOT 55 % like the social one).
 */
final class TaxOptimizerTest extends TestCase
{
    private TaxOptimizer $opt;
    /** @var array<string,mixed> */
    private array $c;

    protected function setUp(): void
    {
        $this->opt = new TaxOptimizer();
        $this->c = TaxConstants::forYear(2025);
    }

    /** @param array<string,mixed> $over @return array<string,mixed> */
    private function profile(array $over = []): array
    {
        return $over + [
            'activity_rate' => 60, 'flat_tax_band' => 'band1', 'is_vat_payer' => false,
            'is_secondary' => false, 'spouse_credit' => false, 'children_count' => 0,
            'mortgage_interest' => 0, 'pension_contrib' => 0, 'life_insurance' => 0, 'donations' => 0,
        ];
    }

    public function testRegularBasic60Percent(): void
    {
        $r = $this->opt->compare($this->profile(), 1_200_000, $this->c)['regular'];
        self::assertSame(720000.0, $r['expenses']);     // 60 % flat-rate expenses
        self::assertSame(480000.0, $r['tax_base']);     // 1,2M − 720k
        self::assertSame(41160.0, $r['income_tax']);    // 72 000 − 30 840 sleva
        self::assertSame(77088.0, $r['social']);        // max(264k, 195 540) × 29,2 %
        self::assertSame(37711.0, $r['health']);        // minimum base 279 342 × 13.5 %
        self::assertSame(155959.0, $r['total']);
        self::assertSame(1044041.0, $r['net_income']);  // income - contributions
        self::assertEqualsWithDelta(0.13, $r['effective_rate'], 0.0001);
    }

    /**
     * Key regression test of the fix: health base = 50 % of the profit, social 55 %. With a profit where 50 % is
     * above the minimum base, 540 000 (50 %) must be used, not 594 000 (55 %).
     */
    public function testHealthBaseIs50PercentNot55(): void
    {
        $r = $this->opt->compare($this->profile(['activity_rate' => 40, 'flat_tax_band' => 'none']), 1_800_000, $this->c)['regular'];
        self::assertSame(720000.0, $r['expenses']);     // min(40 %, strop 800k) → 720k
        self::assertSame(173448.0, $r['social']);       // 594 000 (55 %) × 29,2 %
        self::assertSame(72900.0, $r['health']);        // 540 000 (50 %) × 13,5 %  ← NE 80 190
    }

    /** Progressive 23 % above the threshold + the cap of the flat-rate expenses. */
    public function testProgressiveRateAndExpenseCap(): void
    {
        $r = $this->opt->compare($this->profile(['activity_rate' => 40, 'flat_tax_band' => 'none']), 2_500_000, $this->c)['regular'];
        self::assertSame(800000.0, $r['expenses']);     // cap of the 40 % flat-rate expenses
        self::assertSame(1700000.0, $r['tax_base']);
        // 1 676 052 × 15 % + (1 700 000 − 1 676 052) × 23 % = 256 916
        self::assertSame(256916.0, $r['tax_gross']);
    }

    /** Child tax bonus: income_tax can go negative. */
    public function testChildTaxBonusGoesNegative(): void
    {
        $r = $this->opt->compare($this->profile(['children_count' => 3]), 400_000, $this->c)['regular'];
        // tax 24 000 - credit 30 840 = 0; - (15 204 + 22 320 + 27 840) = -65 364
        self::assertSame(-65364.0, $r['income_tax']);
        self::assertTrue($r['is_bonus']);
        self::assertSame(57098.0, $r['social']);        // minimum base 195 540 (low profit)
    }

    /** A secondary activity uses the LOWER minimum social assessment base. */
    public function testSecondaryActivityUsesSecondaryMinBase(): void
    {
        $r = $this->opt->compare($this->profile(['is_secondary' => true]), 100_000, $this->c)['regular'];
        self::assertSame(17951.0, $r['social']);        // 61 476 × 29,2 % (ne 195 540)
    }

    /**
     * estimateMonthly() = anualizace (×12) stejnou logikou jako computeRegular(),
     * then / 12. The monthly income / costs used (100k / 60k) annualised give exactly the yearly figures of
     * testRegularBasic60Percent (1.2M income, 720k expenses), so the yearly intermediate results (income_tax 41160,
     * social 77088, health 37711) must match.
     */
    public function testEstimateMonthlyMatchesAnnualizedRegular(): void
    {
        $r = $this->opt->estimateMonthly($this->profile(), 100_000.0, 60_000.0, $this->c);
        self::assertSame(100000.0, $r['revenue']);
        self::assertSame(60000.0, $r['expenses']);
        self::assertSame(40000.0, $r['profit']);
        self::assertSame(3430.0, $r['income_tax']);   // 41 160 / 12
        self::assertSame(6424.0, $r['social']);        // 77 088 / 12
        self::assertSame(3143.0, $r['health']);         // round(37 711 / 12)
        self::assertSame(27003.0, $r['net_income']);    // profit 40 000 - (3430 + 6424 + 3143) of contributions
    }

    /**
     * Regression test: with flat-rate expenses the tax / insurance must be computed from the flat rate (% of the
     * income), NOT from the actual costs paid, even when the actual costs are much lower. The actual costs (10k) are
     * only used for the "expenses" / "profit" display (real cash), not for the tax base.
     */
    public function testEstimateMonthlyUsesPausalRateForTaxNotRealExpenses(): void
    {
        $r = $this->opt->estimateMonthly($this->profile(), 100_000.0, 10_000.0, $this->c);
        self::assertSame(10000.0, $r['expenses']);      // actual costs, display only
        self::assertSame(90000.0, $r['profit']);        // 100k - 10k real cash flow
        // Tax / insurance computed from the 60 % flat rate (720k), as if the actual costs were 60k, hence the SAME
        // contributions as testEstimateMonthlyMatchesAnnualizedRegular.
        self::assertSame(3430.0, $r['income_tax']);
        self::assertSame(6424.0, $r['social']);
        self::assertSame(3143.0, $r['health']);
        // The net income however comes from the real profit 90 000 (not 40 000): 90 000 - contributions.
        self::assertSame(77003.0, $r['net_income']);
    }

    /**
     * Cap of the flat-rate expenses: expense_caps[rate] = rate % × 2 000 000 (see TaxConstants), so even with a high
     * annualised income (300k / month = 3.6M / year) the flat-rate expenses of the tax base do not exceed 720 000
     * (60 % of 2M), NOT 60 % of the actual income (2.16M).
     */
    public function testEstimateMonthlyCapsPausalExpensesAt2MIncome(): void
    {
        $r = $this->opt->estimateMonthly($this->profile(), 300_000.0, 0.0, $this->c);
        // With the cap (720k, NOT 60 % × 3.6M = 2 160 000) the yearly tax base is 3 600 000 - 720 000 = 2 880 000
        // -> monthly tax 32 256 (verified with the computeRegular logic). Without the cap the expenses would be three
        // times higher and the tax noticeably lower.
        self::assertSame(32256.0, $r['income_tax']);
    }

    /** Actual expenses (tax records) instead of the flat rate. */
    public function testActualExpensesOverridePausal(): void
    {
        $r = $this->opt->compare(
            $this->profile(['use_actual_expenses' => true, 'actual_expenses' => 300000]),
            1_000_000, $this->c
        )['regular'];
        self::assertTrue($r['use_actual']);
        self::assertSame(300000.0, $r['expenses']);   // actual, NOT the 600 000 flat rate
        self::assertSame(74160.0, $r['income_tax']);  // (700k × 15 %) − 30 840
        self::assertSame(112420.0, $r['social']);     // 385 000 (55 %) × 29,2 %
        self::assertSame(47250.0, $r['health']);      // 350 000 (50 %) × 13,5 %
        self::assertSame(766170.0, $r['net_income']);
    }

    /** Flat tax: income above the ceiling of the declared band -> a higher band + surcharge. */
    public function testPausalBandUpgradeSurcharge(): void
    {
        $cmp = $this->opt->compare($this->profile(['activity_rate' => 40, 'flat_tax_band' => 'band1']), 1_200_000, $this->c);
        $p = $cmp['pausal'];
        self::assertTrue($p['applicable']);
        self::assertSame('band2', $p['effective']);     // band1 strop 1M < 1,2M → band2
        self::assertSame(200940.0, $p['total']);
        self::assertSame(96348.0, $p['surcharge']);     // 200 940 − 104 592
    }

    /** A VAT payer cannot use the flat-tax regime -> the regular one wins. */
    public function testVatPayerHasNoPausal(): void
    {
        $cmp = $this->opt->compare($this->profile(['is_vat_payer' => true]), 800_000, $this->c);
        self::assertFalse($cmp['pausal']['applicable']);
        self::assertSame('vat_payer', $cmp['pausal']['reason']);
        self::assertSame('regular', $cmp['winner']);
        self::assertNull($cmp['delta_regular_minus_pausal']);
    }

    /** Winner and delta: for a small self-employed person the flat tax is cheaper. */
    public function testWinnerIsPausalForSmallTrader(): void
    {
        $cmp = $this->opt->compare($this->profile(), 1_200_000, $this->c);
        self::assertSame('pausal', $cmp['winner']);
        self::assertSame(104592.0, $cmp['pausal']['total']);
        self::assertSame(51367.0, $cmp['delta_regular_minus_pausal']); // 155 959 − 104 592
    }

    /** Prediction: run rate, projection and the month of crossing 2M + the advice to postpone. */
    public function testPredictProjectionAndVatCrossing(): void
    {
        $pred = $this->opt->predict($this->profile(), 1_000_000, 6, $this->c);
        self::assertSame(2000000.0, $pred['projected']);   // 6 months -> × 2
        $vatLow = array_values(array_filter($pred['crossings'], fn ($x) => $x['key'] === 'vat_low'))[0];
        self::assertTrue($vatLow['will_cross']);
        self::assertSame(12, $vatLow['month']);
        self::assertNotNull($pred['defer_advice']);
    }

    /** The secondary limit only with is_secondary; measured against the PROFIT (60 % flat rate -> profit 40 %). */
    public function testPredictSecondarySocialThreshold(): void
    {
        // Without a secondary activity the block is not computed at all.
        $pred = $this->opt->predict($this->profile(), 150_000, 6, $this->c);
        self::assertNull($pred['secondary_social']);

        // Secondary + 60 % flat rate: projected income 300k -> profit 120k >= 111 736 -> crosses.
        $cross = $this->opt->predict($this->profile(['is_secondary' => true]), 150_000, 6, $this->c);
        self::assertSame(120000.0, $cross['secondary_social']['projected_profit']); // 300k − 60 %
        self::assertSame(111736.0, $cross['secondary_social']['threshold']);
        self::assertTrue($cross['secondary_social']['will_cross']);
        self::assertSame(12, $cross['secondary_social']['month']); // ceil(111 736 / 10 000)

        // A low profit (projection 100k -> profit 40k) stays under the limit.
        $under = $this->opt->predict($this->profile(['is_secondary' => true]), 50_000, 6, $this->c);
        self::assertFalse($under['secondary_social']['will_cross']);
        self::assertNull($under['secondary_social']['month']);
    }

    /**
     * A rate change in the middle of a year (band 1 9 984 -> 9 162 Kč from 1 July, as announced for 2026 before
     * Act 90/2026 Sb.): the annual amount is the sum of the schedule, `monthly` is the last valid advance, NOT the
     * average 114 876 / 12 = 9 573 that was not payable in any month.
     */
    public function testPausalMidYearRateChange(): void
    {
        $c = TaxConstants::withDerived(['pausal_monthly' => [
            ['from' => '2026-01-01', 'band1' => 9984, 'band2' => 16745, 'band3' => 27139],
            ['from' => '2026-07-01', 'band1' => 9162, 'band2' => 16745, 'band3' => 27139],
        ]] + TaxConstants::forYear(2026), 2026);
        $p = $this->opt->compare($this->profile(['flat_tax_band' => 'band1']), 900_000, $c)['pausal'];

        self::assertSame(114876.0, $p['total']);
        self::assertSame(9162, $p['monthly']);
        self::assertSame([9984, 9162], array_column($p['monthly_periods'], 'amount'));
        self::assertSame([6, 6], array_column($p['monthly_periods'], 'months'));

        // The overpayment of the half-year paid at the higher rate and the next advance reduced by it.
        self::assertSame('2026-07-01', $p['rate_change']['from']);
        self::assertSame(4932.0, $p['rate_change']['overpaid']);   // (9 984 − 9 162) × 6
        self::assertSame(4230.0, $p['rate_change']['reduced_advance']); // 9 162 − 4 932
    }

    /** A year with a single rate: no change, the monthly advance = annual / 12. */
    public function testPausalSingleRateYearHasNoRateChange(): void
    {
        $p = $this->opt->compare($this->profile(['flat_tax_band' => 'band1']), 900_000, $this->c)['pausal'];
        self::assertSame(104592.0, $p['total']);
        self::assertSame(8716, $p['monthly']);
        self::assertNull($p['rate_change']);
        self::assertCount(1, $p['monthly_periods']);

        // 2026: Act 90/2026 Sb. lowered band 1 back to January, 12 × 9 162.
        $p = $this->opt->compare($this->profile(['flat_tax_band' => 'band1']), 900_000, TaxConstants::forYear(2026))['pausal'];
        self::assertSame(109944.0, $p['total']);
        self::assertSame(9162, $p['monthly']);
        self::assertNull($p['rate_change']);
    }

    /**
     * 2027 credits of Act 180/2026 Sb. on 1.2 M at 60 %: base 480 000, tax 72 000. Credits 30 840 (taxpayer)
     * + 1 005 (student, 3/12 of 4 020) + 28 500 (preschool 3 600 + 30 000 capped at 24 900) + 5 000 (sales records,
     * 15 % × 480 000 − 30 840 = 41 160 > 5 000) = 65 345 → 6 655; the child benefit 37 524 then gives a bonus.
     */
    public function testCredits2027(): void
    {
        $c = TaxConstants::forYear(2027);
        $profile = $this->profile([
            'flat_tax_band' => 'none', 'children_count' => 2, 'student_months' => 3,
            'childcare_expenses' => [3600, 30000], 'sales_records_first_year' => true,
        ]);
        $r = $this->opt->compare($profile, 1_200_000, $c)['regular'];

        self::assertSame(72000.0, $r['tax_gross']);
        self::assertSame(30840.0, $r['credit_taxpayer']);
        self::assertSame(1005.0, $r['credit_student']);
        self::assertSame(28500.0, $r['credit_childcare']);
        self::assertSame(5000.0, $r['credit_sales_records']);
        self::assertSame(37524.0, $r['child_credit']);
        self::assertSame(-30869.0, $r['income_tax']);    // 72 000 − 65 345 − 37 524

        // The monthly estimate shares the credits: the same year spread over 12 months.
        $m = $this->opt->estimateMonthly($profile, 100_000, 0, $c);
        self::assertSame(-2572.0, $m['income_tax']);     // −30 869 / 12
    }

    /** § 35be(1)(b): 15 % of the § 7 base minus the basic credit when that is below 5 000, nothing when negative. */
    public function testSalesRecordsCreditFollowsTheProfit(): void
    {
        $c = TaxConstants::forYear(2027);
        $p = $this->profile(['flat_tax_band' => 'none', 'sales_records_first_year' => true]);

        // Profit 220 000: 33 000 − 30 840 = 2 160.
        self::assertSame(2160.0, $this->opt->compare($p, 550_000, $c)['regular']['credit_sales_records']);
        // Profit 120 000: 18 000 − 30 840 < 0.
        self::assertSame(0.0, $this->opt->compare($p, 300_000, $c)['regular']['credit_sales_records']);
    }

    /** The new credits only reduce the tax to zero; the bonus comes from the child benefit alone. */
    public function testNewCreditsDoNotCreateABonus(): void
    {
        $c = TaxConstants::forYear(2027);
        $p = $this->profile(['flat_tax_band' => 'none', 'children_count' => 1, 'childcare_expenses' => [24900, 20000]]);
        $r = $this->opt->compare($p, 300_000, $c)['regular'];

        // Base 120 000, tax 18 000 < 30 840 + 24 900; only the first (dependent) child's fees count.
        self::assertSame(24900.0, $r['credit_childcare']);
        self::assertSame(-15204.0, $r['income_tax']);
    }

    /** A year before 2027 has the credits at zero even when the profile asks for them. */
    public function testNewCreditsDoNotApplyBefore2027(): void
    {
        $p = $this->profile([
            'flat_tax_band' => 'none', 'children_count' => 1, 'student_months' => 12,
            'childcare_expenses' => [10000], 'sales_records_first_year' => true,
        ]);
        $r = $this->opt->compare($p, 1_200_000, TaxConstants::forYear(2026))['regular'];

        self::assertSame([0.0, 0.0, 0.0], [$r['credit_student'], $r['credit_childcare'], $r['credit_sales_records']]);
        self::assertSame(25956.0, $r['income_tax']);     // 72 000 − 30 840 − 15 204
    }
}
