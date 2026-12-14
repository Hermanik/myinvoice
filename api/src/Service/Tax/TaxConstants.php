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
 *  - flat tax (paušální daň) 2025 8 716/16 745/27 139 CZK per month; 2026 9 984/16 745/27 139 until June, band 1 is
 *    9 162 from 1. 7. 2026; 2027 9 661/16 745/27 139 (only the pension part of band 1 follows the OSVČ minimum)
 *  - average wage 2025 46 557 CZK, 2026 48 967 CZK, 2027 51 663 CZK; the 23 % threshold is 36 times that
 *  - assessment base: social 55 % of the profit, health 50 % of the profit (§ 7)
 *  - minimum yearly assessment base: social, main activity 35 % of the average wage × 12 (2025, 2026 and 2027;
 *    Act 90/2026 Sb. reverted the 40 % of early 2026 for the whole year), health 50 % of the average wage × 12
 */
final class TaxConstants
{
    /**
     * Constants for the given year; an unknown year falls back to the nearest earlier known one
     * (so future years get the last verified values instead of a hard-wired
     * year), a year before the start of the table falls back to the oldest known one.
     *
     * `pausal_annual` is derived from the monthly advance schedule for the REQUESTED year
     * ({@see PausalSchedule}) — for a fallback this yields "last valid rate × 12".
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
     * Fills in derived keys (currently only `pausal_annual` from `pausal_monthly`).
     * Also called by the repository after merging the DB override, so a stored annual amount
     * cannot override the monthly schedule.
     *
     * @param array<string, mixed> $constants
     * @return array<string, mixed>
     */
    public static function withDerived(array $constants, int $year): array
    {
        $segments = PausalSchedule::normalize($constants['pausal_monthly'] ?? []);
        if ($segments === []) {
            // Legacy override without a schedule: take the annual amount literally, derive the monthly
            // values only for display.
            $constants['pausal_monthly'] = PausalSchedule::fromAnnual($year, $constants['pausal_annual'] ?? []);
            return $constants;
        }
        // The schedule is anchored to the requested year: segments from another year (fallback to
        // the last known year) are collapsed to the single rate valid on 1. 1. — for a future
        // year the last known advance applies all year, not a repeated mid-year step.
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
            // Flat tax (paušální daň) — monthly advance by band; a segment applies from `from`
            // until the next one takes over. The annual amount (`pausal_annual`) is derived.
            'pausal_monthly' => [
                ['from' => '2025-01-01', 'band1' => 8716, 'band2' => 16745, 'band3' => 27139],
            ],
            // Band ceilings by income × expense flat rate (§7a ZDP).
            // Key = expense flat rate (výdajový paušál); value = ceiling for [band1, band2, band3].
            // Note: SummaryAction::FLAT_TAX_BANDS holds a simplified (activity-neutral)
            // variant of the same ceilings; unifying the dashboard on this source is a follow-up.
            'band_ceilings' => [
                30 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                40 => ['band1' => 1000000, 'band2' => 1500000, 'band3' => 2000000],
                60 => ['band1' => 1500000, 'band2' => 2000000, 'band3' => 2000000],
                80 => ['band1' => 2000000, 'band2' => 2000000, 'band3' => 2000000],
            ],
            // Credits and allowances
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
            'tax_high_threshold'  => 1676052, // 36× average wage 2025 (46 557)
            // Insurance — rates and assessment bases (% of profit §7)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55, // social: 55 % of profit
            'health_assessment_pct' => 0.50, // health: 50 % of profit
            'social_min_base_main'      => 195540, // 35 % × 46 557 × 12
            'social_min_base_secondary' => 61476,  // min. annual base, secondary activity
            // Decisive amount (tax base / profit) for mandatory pension insurance participation
            // in secondary self-employment — below it social insurance is not paid (ČSSZ).
            'social_secondary_participation_threshold' => 111736, // 2025
            'health_min_base'           => 279342, // 50 % × 46 557 × 12
            // Expense flat rates — cap on deductible expenses by rate
            'expense_caps' => [30 => 600000, 40 => 800000, 60 => 1200000, 80 => 1600000],
            // Deductions — ceilings
            'mortgage_cap' => 150000,
            'pension_cap'  => 48000,
            // VAT — applies to ALL payers (not only OSVČ)
            'vat_limit_low'  => 2000000,
            'vat_limit_high' => 2536500,
            'vat_rate_standard' => 21.0,  // standard rate § 47 ZDPH
            'vat_rate_reduced'  => 12.0,  // reduced rate (single 12 % since 2024)
            'kh_item_threshold' => 10000, // KH limit: above → A.4/B.2 itemised, up to → A.5/B.3 summed
        ],
        2026 => [
            'year' => 2026,
            // The band 1 advance drops from 9 984 to 9 162 CZK from 1. 7. 2026 (Act 90/2026 Sb. on the OSVČ minimum),
            // so the schedule adds up to 6 × 9 984 + 6 × 9 162 = 114 876 CZK, not 12 × 9 984. These are the amounts
            // payable at the time: the Act applies the lower pension advance from 1. 1. 2026, the difference of the
            // first half-year is an overpayment the taxpayer gets back or offsets, which the schedule does not model.
            'pausal_monthly' => [
                ['from' => '2026-01-01', 'band1' => 9984, 'band2' => 16745, 'band3' => 27139],
                ['from' => '2026-07-01', 'band1' => 9162, 'band2' => 16745, 'band3' => 27139],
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
            'tax_high_threshold'  => 1762812, // 36× average wage 2026 (48 967)
            'social_rate'         => 0.292,
            'health_rate'         => 0.135,
            'social_assessment_pct' => 0.55,
            'health_assessment_pct' => 0.50,
            // 12 × 17 139 (35 % × 48 967, rounded up). Act 90/2026 Sb., art. II point 5, applies 35 % to the whole
            // year. The advances for January to June were still payable from 40 % (5 720 CZK a month, art. II point 1);
            // one yearly base cannot express that, so the minimum monthly advance reads 5 005 CZK for all of 2026.
            'social_min_base_main'      => 205668,
            'social_min_base_secondary' => 64644,  // min. annual base, secondary activity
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
            // § 35bd: proven expenses for placing a dependent child in a preschool facility (kindergarten, children's group (dětská skupina) or a
            // comparable licensed facility), per child at most the minimum wage: 24 900 CZK in 2027 (MPSV notice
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
