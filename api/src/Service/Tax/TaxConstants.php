<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

/**
 * Yearly tax constants (CZ): reference DEFAULTS / fallback.
 *
 * Production reads them through {@see \MyInvoice\Repository\TaxConstantsRepository}, which returns the admin override
 * from the `tax_constants` table (migration 0079) and only without an override for the year falls back to these values.
 * This class is therefore the only source of default numbers in the code (and the fallback for tests / CLI without a DB).
 *
 * 2025 and 2026 verified in 2026-07 against Finanční správa / ČSSZ / VZP, 2027 and the 2026 pension minimum in 2026-12
 * against the statutes:
 *  - flat tax (paušální daň) 2025 8 716/16 745/27 139 CZK per month; 2026 9 162/16 745/27 139 (band 1 lowered from
 *    9 984 back to January by Act 90/2026 Sb.); 2027 9 661/16 745/27 139 (only the pension part of band 1 follows
 *    the OSVČ minimum)
 *  - average wage 2025 46 557 CZK, 2026 48 967 CZK, 2027 51 663 CZK; the 23 % threshold is 36 times that
 *  - assessment base: social 55 % of the profit, health 50 % of the profit (§ 7)
 *  - minimum yearly assessment base: social, main activity 35 % of the average wage × 12 (2025, 2026 and 2027;
 *    Act 90/2026 Sb. reverted the 40 % of early 2026 for the whole year), health 50 % of the average wage × 12
 */
final class TaxConstants
{
    /**
     * Constants of the year; an unknown year falls back to the closest earlier known one (future years get the last
     * verified values, not a hard-wired year), a year before the table to the oldest known one.
     *
     * `pausal_annual` is derived from the schedule of monthly advances for the REQUESTED year ({@see PausalSchedule}),
     * so a fallback year comes out as "the last valid advance × 12".
     * @return array<string, mixed>
     */
    public static function forYear(int $year): array
    {
        if (isset(self::TABLE[$year])) {
            return self::withDerived(self::TABLE[$year], $year);
        }
        $known = self::availableYears();
        $below = array_filter($known, static fn (int $y): bool => $y < $year);
        return self::withDerived(self::TABLE[$below !== [] ? max($below) : min($known)], $year);
    }

    /**
     * Adds the derived keys (today only `pausal_annual` from `pausal_monthly`). The repository calls it too after
     * merging the DB override, so a stored annual amount cannot override the monthly schedule.
     *
     * @param array<string, mixed> $constants
     * @return array<string, mixed>
     */
    public static function withDerived(array $constants, int $year): array
    {
        $segments = PausalSchedule::normalize($constants['pausal_monthly'] ?? []);
        if ($segments === []) {
            // Legacy override without a schedule: the annual amount is taken literally, the monthly values are only
            // derived for display.
            $constants['pausal_monthly'] = PausalSchedule::fromAnnual($year, $constants['pausal_annual'] ?? []);
            return $constants;
        }
        // The schedule is anchored to the requested year: segments of another year (fallback to the last known year)
        // collapse into the single advance valid on 1 January, so a future year pays the last known advance all year,
        // not a repeated mid-year step.
        $anchored = [['from' => sprintf('%04d-01-01', $year)] + PausalSchedule::monthlyAt($year, 1, $segments)];
        foreach ($segments as $seg) {
            if (substr((string) $seg['from'], 0, 4) === (string) $year) {
                $anchored[] = $seg;
            }
        }
        $segments = PausalSchedule::normalize($anchored);

        $constants['pausal_monthly'] = $segments;
        $constants['pausal_annual']  = PausalSchedule::annual($year, $segments);
        return $constants;
    }

    public static function availableYears(): array
    {
        return array_keys(self::TABLE);
    }

    private const TABLE = [
        2025 => [
            'year' => 2025,
            // Flat tax: the monthly advance per band; a segment applies from `from` until the next one replaces it.
            // The annual amount (`pausal_annual`) is derived.
            'pausal_monthly' => [
                ['from' => '2025-01-01', 'band1' => 8716, 'band2' => 16745, 'band3' => 27139],
            ],
            // Band ceilings by income × flat-rate expense percentage (§ 7a ZDP).
            // Key = flat-rate expense percentage; value = ceiling for [band1, band2, band3].
            // Note: SummaryAction::FLAT_TAX_BANDS keeps a simplified (activity-neutral) variant of the same ceilings;
            // moving the dashboard onto this source is a follow-up.
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            // Tax credits and child benefits
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'child_credits'   => [15204, 22320, 27840], // 1st, 2nd, 3rd+ child (3rd+ repeats)
            // Credits of Act 180/2026 Sb. that exist only from 2027 (see the 2027 entry).
            'credit_student'       => 0,
            'childcare_cap'        => 0,
            'credit_sales_records' => 0,
            // Income tax
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1676052, // 36 × average wage 2025 (46 557)
            // Insurance: rates and assessment bases (% of the § 7 profit)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55, // social: 55 % of the profit
            'health_assessment_pct' => 0.50, // health: 50 % of the profit
            'social_min_base_main'      => 195540, // 35 % × 46 557 × 12
            'social_min_base_secondary' => 61476,  // minimum yearly base, secondary activity
            // Decisive amount (tax base / profit) for mandatory pension insurance of a secondary activity: below it no
            // social insurance is paid (ČSSZ).
            'social_secondary_participation_threshold' => 111736, // 2025
            'health_min_base'           => 279342, // 50 % × 46 557 × 12
            // Flat-rate expenses: cap of the claimable expenses per percentage
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // Deductions: caps
            'mortgage_cap' => 150000,
            'pension_cap'  => 48000,
            // VAT: applies to ALL payers (not only the self-employed)
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,  // standard rate, § 47 ZDPH
            'vat_rate_reduced'  => 12.0,  // reduced rate (a single 12 % since 2024)
            'kh_item_threshold' => 10000, // control statement limit: above -> A.4/B.2 one by one, up to it -> A.5/B.3 in total
        ],
        2026 => [
            'year' => 2026,
            // Band 1 is 9 162 CZK for the whole year, 12 × 9 162 = 109 944 CZK. Act 90/2026 Sb. (in force since
            // 1. 7. 2026) lowered the OSVČ pension minimum, and its art. II point 4 sets the pension advances of the
            // flat-tax regime by the new wording "za období od 1. ledna 2026". The 9 984 CZK announced for 2026 and paid
            // until June is therefore an overpayment of 822 CZK a month, which the timeline shows on a standing order.
            'pausal_monthly' => [
                ['from' => '2026-01-01', 'band1' => 9162, 'band2' => 16745, 'band3' => 27139],
            ],
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'child_credits'   => [15204, 22320, 27840],
            'credit_student'       => 0,
            'childcare_cap'        => 0,
            'credit_sales_records' => 0,
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1762812, // 36 × average wage 2026 (48 967)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55,
            'health_assessment_pct' => 0.50,
            // 12 × 17 139 (35 % × 48 967, rounded up). Act 90/2026 Sb., art. II point 5, applies 35 % to the whole
            // year. Outside the flat-tax regime the advances for January to June were still payable from 40 %
            // (5 720 CZK a month, art. II point 1); one yearly base cannot express that, so the minimum monthly
            // advance reads 5 005 CZK for all of 2026.
            'social_min_base_main'      => 205668,
            'social_min_base_secondary' => 64644,  // minimum yearly base, secondary activity
            'social_secondary_participation_threshold' => 117521, // 2026 (ČSSZ)
            'health_min_base'           => 293802, // 50 % × 48 967 × 12
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            'mortgage_cap' => 150000,
            'pension_cap'  => 48000,
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,
            'vat_rate_reduced'  => 12.0,
            'kh_item_threshold' => 10000,
        ],
        2027 => [
            'year' => 2027,
            // Average wage 2027 = 51 663 CZK: general assessment base 48 900 × coefficient 1.0565, rounded up
            // (government regulation 177/2026 Sb., § 1).
            // Flat tax, band 1: income tax 100 (§ 38lk ZDP) + pension 6 073 (29.2 % of the minimum monthly base raised
            // by 15 %, § 14 of Act 589/1992 Sb.) + health 3 488; bands 2 and 3 stand on fixed bases and do not change.
            // Not included: the optional 1 400 CZK surcharge that frees a band 1 payer from the sales records (EET),
            // § 38lk(8) ZDP as amended by Act 180/2026 Sb.
            'pausal_monthly' => [
                ['from' => '2027-01-01', 'band1' => 9661, 'band2' => 16745, 'band3' => 27139],
            ],
            // § 7a ZDP, unchanged.
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            // § 35ba(1)(a), § 35bb(1) and § 35c(1) ZDP, unchanged.
            'credit_taxpayer' => 30840,
            'credit_spouse'   => 24840,
            'child_credits'   => [15204, 22320, 27840],
            // New credits of Act 180/2026 Sb. (part two, point 18; § 35ba(1)(f) to (h) ZDP), from the 2027 tax period.
            // All three only reduce the tax down to zero and come before the child benefit (§ 35c).
            // § 35bc: student up to 26 (full-time doctoral study up to 28), 1/12 for each month of study.
            'credit_student'       => 4020,
            // § 35bd: proven expenses for placing a dependent child in a preschool facility (MŠ, dětská skupina or a
            // comparable licensed facility), per child at most the minimum wage: 24 900 CZK in 2027 (sdělení MPSV
            // 171/2026 Sb.).
            'childcare_cap'        => 24900,
            // § 35be: 5 000 CZK, or the positive difference between 15 % of the § 7 partial tax base and the basic
            // taxpayer credit when smaller; only in the first tax period with a recorded sale.
            'credit_sales_records' => 5000,
            // § 16 ZDP.
            'tax_rate_low'        => 0.15,
            'tax_rate_high'       => 0.23,
            'tax_high_threshold'  => 1859868, // 36 × 51 663
            // Rates and assessment bases: Act 589/1992 Sb. (§ 5b, § 7) and Act 592/1992 Sb. (§ 2, § 3a), unchanged.
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55,
            'health_assessment_pct' => 0.50,
            // § 14(5) and (13) of Act 589/1992 Sb.: the monthly minimum is rounded up to whole crowns.
            'social_min_base_main'      => 216996, // 12 × 18 083 (35 % × 51 663)
            'social_min_base_secondary' => 68196,  // 12 × 5 683 (11 % × 51 663)
            // § 10(2) of Act 155/1995 Sb.: 2.4 × (48 900 × 1.0565) = 123 990.84, rounded up. The product is not
            // rounded first (the published 2025 and 2026 thresholds follow the same rule).
            'social_secondary_participation_threshold' => 123991,
            // § 3a(2) of Act 592/1992 Sb.: 12 × 50 % of the average wage; the monthly 25 831.50 is not rounded.
            'health_min_base'           => 309978,
            // § 7(7) ZDP, unchanged.
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // § 15(4) and (6) ZDP, unchanged.
            'mortgage_cap' => 150000,
            'pension_cap'  => 48000,
            // § 6 and § 47 of the VAT Act 235/2004 Sb., unchanged.
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,
            'vat_rate_reduced'  => 12.0,
            // unverified for 2027: set by the control statement instructions, not by statute; no change announced.
            'kh_item_threshold' => 10000,
        ],
    ];
}
