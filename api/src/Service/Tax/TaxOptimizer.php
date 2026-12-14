<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

/**
 * Tax optimizer (CZ OSVČ) — comparison of regimes and prediction against limits.
 *
 * Stateless, pure functions: input = profile (array) + annual income + year constants
 * (from {@see TaxConstants} or the `tax_constants` table). No DB dependency, so it
 * can be unit tested and run from the CLI.
 *
 * Profile (array, everything optional except activity_rate):
 *   activity_rate    int   30|40|60|80  — expense flat rate (výdajový paušál, activity type)
 *   flat_tax_band    string none|band1|band2|band3
 *   is_vat_payer     bool
 *   is_secondary     bool  — secondary activity (different insurance minimums)
 *   spouse_credit    bool  — conditions for the spouse credit are met (income <68k & child <3)
 *   children_count   int
 *   student_months   int   0–12, months at whose start the taxpayer was a student (§ 35bc ZDP, from 2027)
 *   childcare_expenses list<float> preschool placement expenses per dependent child (§ 35bd ZDP, from 2027)
 *   sales_records_first_year bool first tax period with a recorded sale (§ 35be ZDP, from 2027)
 *   mortgage_interest float
 *   pension_contrib  float
 *   life_insurance   float
 *   donations        float
 */
final class TaxOptimizer
{
    private const BAND_ORDER = ['band1', 'band2', 'band3'];

    /**
     * Main entry point for the retrospective: compares the available regimes for a closed year.
     *
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $c konstanty roku
     * @return array<string,mixed>
     */
    public function compare(array $profile, float $income, array $c): array
    {
        $pausal  = $this->computePausal($profile, $income, $c);
        $regular = $this->computeRegular($profile, $income, $c);

        $candidates = [];
        if ($pausal['applicable']) {
            $candidates['pausal'] = $pausal['total'];
        }
        $candidates['regular'] = $regular['total'];

        asort($candidates);
        $winner = array_key_first($candidates);

        $delta = null;
        if (isset($candidates['pausal'])) {
            $delta = round($regular['total'] - $pausal['total'], 0); // +: flat tax cheaper
        }

        return [
            'year'    => $c['year'],
            'income'  => round($income, 0),
            'pausal'  => $pausal,
            'regular' => $regular,
            'winner'  => $winner,
            'delta_regular_minus_pausal' => $delta,
        ];
    }

    /**
     * Determines the effective flat tax band from income × activity type and the declared band.
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    private function effectiveBand(string $declared, int $activityRate, float $income, array $c): array
    {
        if ($declared === 'none' || !isset($c['pausal_annual'][$declared])) {
            return ['applicable' => false, 'reason' => 'not_in_pausal'];
        }
        if ($income > $c['vat_limit_low']) {
            return ['applicable' => false, 'reason' => 'over_2m', 'declared' => $declared];
        }

        $ceilings = $c['band_ceilings'][$activityRate] ?? $c['band_ceilings'][40];
        $idx = array_search($declared, self::BAND_ORDER, true);
        $surcharge = 0.0;

        // Move up while income exceeds the ceiling of the current band.
        while ($idx < count(self::BAND_ORDER) - 1 && $income > $ceilings[self::BAND_ORDER[$idx]]) {
            $idx++;
        }
        $effective = self::BAND_ORDER[$idx];

        if ($income > $ceilings[$effective]) {
            // Even the highest available band is not enough → outside flat tax (de facto >2M).
            return ['applicable' => false, 'reason' => 'over_2m', 'declared' => $declared];
        }
        if ($effective !== $declared) {
            $surcharge = $c['pausal_annual'][$effective] - $c['pausal_annual'][$declared];
        }

        return [
            'applicable' => true,
            'declared'   => $declared,
            'effective'  => $effective,
            'ceiling'    => $ceilings[$effective],
            'surcharge'  => round($surcharge, 0),
        ];
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    private function computePausal(array $profile, float $income, array $c): array
    {
        $declared = (string) ($profile['flat_tax_band'] ?? 'none');
        $rate = (int) ($profile['activity_rate'] ?? 40);

        if (!empty($profile['is_vat_payer'])) {
            return ['applicable' => false, 'reason' => 'vat_payer', 'total' => null];
        }

        $band = $this->effectiveBand($declared, $rate, $income, $c);
        if (!$band['applicable']) {
            return ['applicable' => false, 'reason' => $band['reason'], 'total' => null];
        }

        $total = (float) $c['pausal_annual'][$band['effective']];
        $schedule = $this->pausalSchedule($band['effective'], $c);

        return [
            'applicable'   => true,
            'effective'    => $band['effective'],
            'declared'     => $band['declared'],
            'surcharge'    => $band['surcharge'],
            // Last valid monthly advance of the year. It is NOT total/12 — the rate may
            // change mid-year (2026: 9 984 → 9 162 CZK from July), in which case the
            // average would match an amount that was not due in any month.
            'monthly'      => $schedule['current'],
            'monthly_periods' => $schedule['periods'],
            'rate_change'  => $schedule['change'],
            'total'        => round($total, 0),
            'note'         => $band['effective'] !== $band['declared'] ? 'doplatek_do_vyssiho_pasma' : null,
        ];
    }

    /**
     * Breakdown of the band's monthly advances in the year + description of the last rate change.
     *
     * `change` serves the UI: when the advance is lowered mid-year, an overpayment arises for the
     * months already paid, which can reduce the nearest advance (§ 38lk ZDP) or be
     * claimed back after the year ends. Both can be derived from the schedule.
     *
     * @param array<string,mixed> $c
     * @return array{current: int|float, periods: list<array<string,mixed>>, change: ?array<string,mixed>}
     */
    private function pausalSchedule(string $band, array $c): array
    {
        $segments = PausalSchedule::normalize($c['pausal_monthly'] ?? []);
        // The year is taken from the schedule — it is anchored to the requested year, whereas
        // `year` in a fallback carries the year of the borrowed table.
        $year = $segments !== []
            ? (int) substr((string) $segments[0]['from'], 0, 4)
            : (int) ($c['year'] ?? date('Y'));
        $periods = [];
        foreach (PausalSchedule::breakdown($year, $segments) as $p) {
            $periods[] = ['from' => $p['from'], 'to' => $p['to'], 'months' => $p['months'], 'amount' => $p[$band]];
        }
        if ($periods === []) {
            $monthly = round(((float) $c['pausal_annual'][$band]) / 12, 2);
            return ['current' => $monthly, 'periods' => [], 'change' => null];
        }

        $last = $periods[count($periods) - 1];
        $change = null;
        if (count($periods) > 1) {
            $prev = $periods[count($periods) - 2];
            $diff = (float) $prev['amount'] - (float) $last['amount'];
            // Months paid at the old (higher) rate → overpayment by which the nearest
            // advance can be reduced. When the rate rises there is no overpayment (the shortfall is
            // settled in the annual settlement), hence only a positive difference.
            $monthsAtPrev = 0;
            foreach ($periods as $p) {
                if ($p['from'] < $last['from']) {
                    $monthsAtPrev += (int) $p['months'];
                }
            }
            $overpaid = $diff > 0 ? round($diff * $monthsAtPrev, 0) : 0.0;
            $change = [
                'from'             => $last['from'],
                'previous_monthly' => $prev['amount'],
                'monthly'          => $last['amount'],
                'months_at_previous' => $monthsAtPrev,
                'overpaid'         => $overpaid,
                // Reduced nearest advance; an overpayment larger than the advance carries over.
                'reduced_advance'  => $overpaid > 0 ? round(max(0.0, (float) $last['amount'] - $overpaid), 0) : null,
            ];
        }

        return ['current' => $last['amount'], 'periods' => $periods, 'change' => $change];
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    private function computeRegular(array $profile, float $income, array $c): array
    {
        $rate = (int) ($profile['activity_rate'] ?? 40);
        // Actual expenses (tax records) OR the expense flat rate % with a cap.
        $useActual = !empty($profile['use_actual_expenses']);
        $expenses = $useActual
            ? max(0.0, (float) ($profile['actual_expenses'] ?? 0))
            : min($income * $rate / 100, (float) ($c['expense_caps'][$rate] ?? PHP_INT_MAX));

        $deductions = min((float) ($profile['mortgage_interest'] ?? 0), (float) $c['mortgage_cap'])
            + min((float) ($profile['pension_contrib'] ?? 0), (float) $c['pension_cap'])
            + (float) ($profile['life_insurance'] ?? 0)
            + (float) ($profile['donations'] ?? 0);

        $base = max(0.0, $income - $expenses - $deductions);

        // Progressive tax 15 % / 23 %
        $thr = (float) $c['tax_high_threshold'];
        $tax = $base <= $thr
            ? $base * $c['tax_rate_low']
            : $thr * $c['tax_rate_low'] + ($base - $thr) * $c['tax_rate_high'];

        // Credits that reduce the tax only down to zero.
        $profit = $income - $expenses;
        $credits = $this->nonRefundableCredits($profile, $profit, $c);
        $taxAfterCredits = max(0.0, $tax - array_sum($credits));

        // The child benefit may go below zero (tax bonus, paid out).
        $childTotal = $this->childCreditTotal((int) ($profile['children_count'] ?? 0), $c['child_credits']);
        $incomeTax = $taxAfterCredits - $childTotal;

        // Insurance from the assessment base (a share of the profit) with the yearly minimums; credits do not affect it.
        // Since 2024 the bases differ: social 55 % of the profit, health 50 %.
        $socMin = !empty($profile['is_secondary']) ? (float) $c['social_min_base_secondary'] : (float) $c['social_min_base_main'];
        $socialBase = max($profit * (float) $c['social_assessment_pct'], $socMin);
        $healthBase = max($profit * (float) $c['health_assessment_pct'], (float) $c['health_min_base']);
        $social = $socialBase * $c['social_rate'];
        $health = $healthBase * $c['health_rate'];

        $total = $incomeTax + $social + $health;

        return [
            'applicable'   => true,
            'expense_rate' => $rate,
            'use_actual'   => $useActual,
            'expenses'     => round($expenses, 0),
            'deductions'   => round($deductions, 0),
            'tax_base'     => round($base, 0),
            'tax_gross'    => round($tax, 0),
            ...$credits,
            'child_credit'    => round($childTotal, 0),
            'income_tax'   => round($incomeTax, 0), // negative = tax bonus
            'is_bonus'     => $incomeTax < 0,
            'social'       => round($social, 0),
            'health'       => round($health, 0),
            'total'        => round($total, 0),
            // Net income = what is actually left (flat-rate expenses are not a real expense,
            // so they are not deducted); effective rate = share of levies in income.
            'net_income'     => round($income - $total, 0),
            'effective_rate' => $income > 0 ? round($total / $income, 4) : 0.0,
        ];
    }

    /**
     * Prediction for the running year: income projection and the month limits are exceeded.
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    public function predict(array $profile, float $ytdIncome, int $monthsElapsed, array $c): array
    {
        $runRate = $monthsElapsed > 0 ? $ytdIncome / $monthsElapsed : 0.0;
        $projected = $runRate * 12;

        $rate = (int) ($profile['activity_rate'] ?? 40);
        $declared = (string) ($profile['flat_tax_band'] ?? 'none');

        // Projection of PROFIT (income − expenses) for the secondary activity limit. Expenses per
        // profile: actual (annual estimate), or expense flat rate % with a cap — same
        // as computeRegular(). The decisive amount is measured against profit, not income.
        $useActual = !empty($profile['use_actual_expenses']);
        $projectedExpenses = $useActual
            ? max(0.0, (float) ($profile['actual_expenses'] ?? 0))
            : min($projected * $rate / 100, (float) ($c['expense_caps'][$rate] ?? PHP_INT_MAX));
        $projectedProfit = max(0.0, $projected - $projectedExpenses);

        // Secondary SVČ: decisive amount for mandatory pension insurance participation.
        // The month is derived from an even profit pace (needs no YTD expenses).
        $secondarySocial = null;
        if (!empty($profile['is_secondary']) && isset($c['social_secondary_participation_threshold'])) {
            $threshold = (float) $c['social_secondary_participation_threshold'];
            $willCross = $projectedProfit >= $threshold;
            $profitRunRate = $projectedProfit / 12;
            $secondarySocial = [
                'threshold'        => $threshold,
                'projected_profit' => round($projectedProfit, 0),
                'will_cross'       => $willCross,
                'month'            => $willCross && $profitRunRate > 0 ? (int) ceil($threshold / $profitRunRate) : null,
            ];
        }

        $thresholds = [];
        if ($declared !== 'none' && isset($c['band_ceilings'][$rate][$declared])) {
            $thresholds[] = ['key' => 'band_ceiling', 'label' => 'strop pásma ' . $declared, 'value' => (float) $c['band_ceilings'][$rate][$declared]];
        }
        $thresholds[] = ['key' => 'vat_low',  'label' => 'limit DPH / paušálu (2 M)', 'value' => (float) $c['vat_limit_low']];
        $thresholds[] = ['key' => 'vat_high', 'label' => 'okamžitý plátce DPH (2,54 M)', 'value' => (float) $c['vat_limit_high']];

        $crossings = [];
        foreach ($thresholds as $t) {
            if ($runRate <= 0) {
                continue;
            }
            $monthReached = ($t['value'] - $ytdIncome) / $runRate + $monthsElapsed;
            $willCross = $projected >= $t['value'];
            $crossings[] = [
                'key'        => $t['key'],
                'label'      => $t['label'],
                'value'      => $t['value'],
                'will_cross' => $willCross,
                'month'      => $willCross ? (int) ceil($monthReached) : null,
            ];
        }

        // Recommendation "postpone the invoice": crossing 2 M happens late in the year → shift to January.
        $defer = null;
        foreach ($crossings as $cr) {
            if ($cr['key'] === 'vat_low' && $cr['will_cross'] && $cr['month'] !== null && $cr['month'] >= 11 && $cr['month'] <= 12) {
                $defer = [
                    'month'   => $cr['month'],
                    'message' => 'Překročení 2 M nastane na konci roku. Posunutím prosincových faktur do ledna zůstaneš pod limitem (neplátce + paušál).',
                ];
            }
        }

        return [
            'year'           => $c['year'],
            'ytd_income'     => round($ytdIncome, 0),
            'months_elapsed' => $monthsElapsed,
            'run_rate'       => round($runRate, 0),
            'projected'      => round($projected, 0),
            'projected_profit' => round($projectedProfit, 0),
            'crossings'      => $crossings,
            'secondary_social' => $secondarySocial,
            'defer_advice'   => $defer,
        ];
    }

    /**
     * Probable net income for a specific (closed) month — an estimate.
     *
     * It cannot be computed exactly: income tax and insurance minimums are computed from the
     * ANNUAL base, not per month. So the month is annualised (× 12) and
     * computed with the same logic as {@see computeRegular()} (expense flat rate
     * OR actual costs, deductions, child credits, minimum assessment
     * bases of insurance), then the levies are divided by 12. Net income = profit (revenue
     * − actual paid costs) minus these monthly levies — the real cash
     * left over. It is "as if this month represented the whole year" — never an
     * exact amount, only an indicative estimate (`$monthExpenses` = actual paid
     * costs of the given month, not the flat rate).
     *
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $c konstanty roku
     * @return array<string,mixed>
     */
    public function estimateMonthly(array $profile, float $monthIncome, float $monthExpenses, array $c): array
    {
        $annualIncome = $monthIncome * 12;

        // Expenses for the TAX BASE (and thereby for the insurance assessment base):
        // same choice as computeRegular() — either the expense flat rate % of income (with a
        // cap), or actual expenses. The flat rate is not real cashflow, so for the
        // display of "costs"/"profit" (informative, real cash) below, $monthExpenses (actually paid
        // received invoices) is always used, regardless of the regime.
        $rate = (int) ($profile['activity_rate'] ?? 40);
        $useActual = !empty($profile['use_actual_expenses']);
        $taxExpensesAnnual = $useActual
            ? $monthExpenses * 12
            : min($annualIncome * $rate / 100, (float) ($c['expense_caps'][$rate] ?? PHP_INT_MAX));

        $deductions = min((float) ($profile['mortgage_interest'] ?? 0), (float) $c['mortgage_cap'])
            + min((float) ($profile['pension_contrib'] ?? 0), (float) $c['pension_cap'])
            + (float) ($profile['life_insurance'] ?? 0)
            + (float) ($profile['donations'] ?? 0);

        $base = max(0.0, $annualIncome - $taxExpensesAnnual - $deductions);

        $thr = (float) $c['tax_high_threshold'];
        $tax = $base <= $thr
            ? $base * $c['tax_rate_low']
            : $thr * $c['tax_rate_low'] + ($base - $thr) * $c['tax_rate_high'];

        $taxProfit = $annualIncome - $taxExpensesAnnual;
        $taxAfterCredits = max(0.0, $tax - array_sum($this->nonRefundableCredits($profile, $taxProfit, $c)));

        $childTotal = $this->childCreditTotal((int) ($profile['children_count'] ?? 0), $c['child_credits']);
        $annualIncomeTax = $taxAfterCredits - $childTotal;

        $socMin = !empty($profile['is_secondary']) ? (float) $c['social_min_base_secondary'] : (float) $c['social_min_base_main'];
        $socialBase = max($taxProfit * (float) $c['social_assessment_pct'], $socMin);
        $healthBase = max($taxProfit * (float) $c['health_assessment_pct'], (float) $c['health_min_base']);
        $annualSocial = $socialBase * $c['social_rate'];
        $annualHealth = $healthBase * $c['health_rate'];

        // Monthly levies = annual / 12 (tax and insurance minimums are computed from the annual
        // base). Rounded values, so the waterfall in the UI adds up to the crown.
        $incomeTax = round($annualIncomeTax / 12, 0);
        $social    = round($annualSocial / 12, 0);
        $health    = round($annualHealth / 12, 0);

        $revenue  = round($monthIncome, 0);
        $expenses = round($monthExpenses, 0);
        $profit   = round($monthIncome - $monthExpenses, 0);

        return [
            'revenue'    => $revenue,
            'expenses'   => $expenses,
            'profit'     => $profit,
            'income_tax' => $incomeTax,
            'social'     => $social,
            'health'     => $health,
            // Net income = real cash left over: profit (revenue − actual paid
            // costs) after subtracting levies. Unlike the annual card (where "costs" are the
            // flat rate, i.e. fictitious, and therefore not deducted), this monthly card works
            // with actual costs, so it includes them in net income — the waterfall adds up.
            'net_income' => $profit - $incomeTax - $social - $health,
        ];
    }

    /**
     * Credits that reduce the tax only down to zero, applied before the child benefit (§ 35c ZDP): the basic taxpayer
     * credit (§ 35ba(1)(a)), the spouse (§ 35bb) and from 2027 the student (§ 35bc), preschool placement (§ 35bd) and
     * sales records (§ 35be) credits of Act 180/2026 Sb. A year without them has their constants at 0.
     *
     * @param array<string,mixed> $profile
     * @param float $profit the § 7 partial tax base (income − expenses) the sales records credit is measured against
     * @param array<string,mixed> $c
     * @return array{credit_taxpayer: float, credit_spouse: float, credit_student: float, credit_childcare: float, credit_sales_records: float}
     */
    private function nonRefundableCredits(array $profile, float $profit, array $c): array
    {
        $taxpayer = (float) $c['credit_taxpayer'];
        $studentMonths = max(0, min(12, (int) ($profile['student_months'] ?? 0)));

        // Only the dependent children count, each capped at the minimum wage (§ 35bd(1)).
        $cap = (float) ($c['childcare_cap'] ?? 0);
        $expenses = is_array($profile['childcare_expenses'] ?? null) ? array_values($profile['childcare_expenses']) : [];
        $childcare = 0.0;
        foreach (array_slice($expenses, 0, max(0, (int) ($profile['children_count'] ?? 0))) as $amount) {
            $childcare += min(max(0.0, (float) $amount), $cap);
        }

        // § 35be(1): 5 000 CZK, or less when 15 % of the § 7 base exceeds the basic credit by less, else nothing.
        $salesRecords = !empty($profile['sales_records_first_year'])
            ? min((float) ($c['credit_sales_records'] ?? 0), max(0.0, 0.15 * $profit - $taxpayer))
            : 0.0;

        return [
            'credit_taxpayer'      => $taxpayer,
            'credit_spouse'        => !empty($profile['spouse_credit']) ? (float) $c['credit_spouse'] : 0.0,
            'credit_student'       => round((float) ($c['credit_student'] ?? 0) * $studentMonths / 12, 0),
            'credit_childcare'     => round($childcare, 0),
            'credit_sales_records' => round($salesRecords, 0),
        ];
    }

    /** @param array<int,int> $credits */
    private function childCreditTotal(int $n, array $credits): float
    {
        $sum = 0.0;
        for ($i = 1; $i <= $n; $i++) {
            $idx = min($i, count($credits)) - 1;
            $sum += $credits[$idx];
        }
        return $sum;
    }
}
