<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Vat\VatStatusSql;
use PDO;

/**
 * Tax profiles (tax_profiles) — per supplier × year — and income aggregation
 * for the tax optimizer. Income = paid issued invoices converted
 * to CZK (cash basis, same as the flat tax limit tracking on the dashboard).
 */
final class TaxProfileRepository
{
    public function __construct(private readonly Connection $db) {}

    /** @return array<string,mixed>|null */
    public function find(int $supplierId, int $year): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, supplier_id, year, activity_rate, use_actual_expenses, actual_expenses,
                    flat_tax_band, is_secondary, spouse_credit, children_count, student_months,
                    childcare_expenses, sales_records_first_year, mortgage_interest,
                    pension_contrib, life_insurance, donations
               FROM tax_profiles WHERE supplier_id = ? AND year = ?'
        );
        $stmt->execute([$supplierId, $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->cast($row);
    }

    /**
     * Creates or updates the profile (UNIQUE supplier_id+year).
     * @param array<string,mixed> $data
     * @return array<string,mixed> stored profile
     */
    public function upsert(int $supplierId, int $year, array $data): array
    {
        $activityRate = (string) ($data['activity_rate'] ?? '60');
        $band = (string) ($data['flat_tax_band'] ?? 'none');
        $childrenCount = max(0, (int) ($data['children_count'] ?? 0));
        // One amount per dependent child; entries beyond the children count are dropped.
        $childcare = array_slice(self::childcareList($data['childcare_expenses'] ?? null), 0, $childrenCount);

        $this->db->pdo()->prepare(
            'INSERT INTO tax_profiles
                (supplier_id, year, activity_rate, use_actual_expenses, actual_expenses, flat_tax_band,
                 is_secondary, spouse_credit, children_count, student_months, childcare_expenses,
                 sales_records_first_year, mortgage_interest, pension_contrib, life_insurance, donations)
             VALUES (:sid, :year, :activity_rate, :use_actual_expenses, :actual_expenses, :flat_tax_band,
                 :is_secondary, :spouse_credit, :children_count, :student_months, :childcare_expenses,
                 :sales_records_first_year, :mortgage_interest, :pension_contrib, :life_insurance, :donations)
             ON DUPLICATE KEY UPDATE
                activity_rate = VALUES(activity_rate),
                use_actual_expenses = VALUES(use_actual_expenses),
                actual_expenses = VALUES(actual_expenses),
                flat_tax_band = VALUES(flat_tax_band),
                is_secondary = VALUES(is_secondary),
                spouse_credit = VALUES(spouse_credit),
                children_count = VALUES(children_count),
                student_months = VALUES(student_months),
                childcare_expenses = VALUES(childcare_expenses),
                sales_records_first_year = VALUES(sales_records_first_year),
                mortgage_interest = VALUES(mortgage_interest),
                pension_contrib = VALUES(pension_contrib),
                life_insurance = VALUES(life_insurance),
                donations = VALUES(donations)'
        )->execute([
            ':sid' => $supplierId,
            ':year' => $year,
            ':activity_rate' => in_array($activityRate, ['30', '40', '60', '80'], true) ? $activityRate : '60',
            ':use_actual_expenses' => !empty($data['use_actual_expenses']) ? 1 : 0,
            ':actual_expenses' => max(0.0, (float) ($data['actual_expenses'] ?? 0)),
            ':flat_tax_band' => in_array($band, ['none', 'band1', 'band2', 'band3'], true) ? $band : 'none',
            ':is_secondary' => !empty($data['is_secondary']) ? 1 : 0,
            ':spouse_credit' => !empty($data['spouse_credit']) ? 1 : 0,
            ':children_count' => $childrenCount,
            ':student_months' => max(0, min(12, (int) ($data['student_months'] ?? 0))),
            ':childcare_expenses' => $childcare === [] ? null : json_encode($childcare),
            ':sales_records_first_year' => !empty($data['sales_records_first_year']) ? 1 : 0,
            ':mortgage_interest' => max(0.0, (float) ($data['mortgage_interest'] ?? 0)),
            ':pension_contrib' => max(0.0, (float) ($data['pension_contrib'] ?? 0)),
            ':life_insurance' => max(0.0, (float) ($data['life_insurance'] ?? 0)),
            ':donations' => max(0.0, (float) ($data['donations'] ?? 0)),
        ]);

        return $this->find($supplierId, $year) ?? [];
    }

    /**
     * Annual income (paid invoices of the given year, converted to CZK).
     * A VAT payer's document counts without VAT, a non-payer's document with VAT (= the invoiced amount);
     * the status is judged PER DOCUMENT on its DUZP, so a year in which the status changed
     * adds up correctly.
     */
    public function annualIncome(int $supplierId, int $year): float
    {
        return $this->incomeSum("i.status = 'paid' AND i.paid_at IS NOT NULL AND YEAR(i.paid_at) = ?", $supplierId, $year);
    }

    /**
     * Issued, not yet paid invoices (issued / sent / reminded; "overdue" is not a status of its own) whose due date
     * falls in the year: the income expected to be paid in it, on top of {@see annualIncome()}. Counted the way a
     * paid invoice is; an invoice already settled by an advance (amount_to_pay fully covered) and a proforma are
     * not income.
     */
    public function unpaidIncomeDueInYear(int $supplierId, int $year): float
    {
        return $this->incomeSum(
            "i.status IN ('issued', 'sent', 'reminded') AND (i.invoice_type = 'credit_note' OR i.amount_to_pay - i.paid_total > 0) AND YEAR(i.due_date) = ?",
            $supplierId,
            $year,
        );
    }

    /**
     * Sum of the income documents of a year in CZK, VAT-aware per document ({@see VatStatusSql::amount()}), without
     * the income marked tax-exempt, by the given conditions on the invoice `i` (one `?` for the year).
     */
    private function incomeSum(string $where, int $supplierId, int $year): float
    {
        $col = VatStatusSql::amount('i');
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$col} * COALESCE(IF(cur.code = 'CZK', 1, i.exchange_rate), 1)), 0)
               FROM invoices i
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
                AND COALESCE(i.income_tax_exempt, 0) = 0
                AND {$where}"
        );
        $stmt->execute([$supplierId, $year]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Annual income marked "exempt from income tax" (income_tax_exempt=1,
     * paid invoices of the given year). Used only for transparent display of
     * "of which excluded from the income tax base" in the tax optimizer —
     * it does NOT enter the tax/insurance calculation (that already excludes exempt income).
     */
    public function annualExemptIncome(int $supplierId, int $year): float
    {
        $col = VatStatusSql::amount('i');
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$col} * COALESCE(IF(cur.code = 'CZK', 1, i.exchange_rate), 1)), 0)
               FROM invoices i
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.status = 'paid'
                AND i.paid_at IS NOT NULL
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
                AND COALESCE(i.income_tax_exempt, 0) = 1
                AND YEAR(i.paid_at) = ?"
        );
        $stmt->execute([$supplierId, $year]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Monthly income of the year [1..12] => CZK (for projecting the running year).
     * @return array<int,float>
     */
    public function monthlyIncome(int $supplierId, int $year): array
    {
        $col = VatStatusSql::amount('i');
        $stmt = $this->db->pdo()->prepare(
            "SELECT MONTH(i.paid_at) AS m,
                    COALESCE(SUM({$col} * COALESCE(IF(cur.code = 'CZK', 1, i.exchange_rate), 1)), 0) AS total
               FROM invoices i
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.status = 'paid'
                AND i.paid_at IS NOT NULL
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
                AND COALESCE(i.income_tax_exempt, 0) = 0
                AND YEAR(i.paid_at) = ?
           GROUP BY MONTH(i.paid_at)"
        );
        $stmt->execute([$supplierId, $year]);
        $out = array_fill(1, 12, 0.0);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['m']] = round((float) $r['total'], 2);
        }
        return $out;
    }

    /**
     * Income for a specific month (paid invoices, 'YYYY-MM', cash basis).
     * For the "net income for last month" estimate in the tax optimizer.
     */
    public function monthIncome(int $supplierId, string $ym): float
    {
        $col = VatStatusSql::amount('i');
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$col} * COALESCE(IF(cur.code = 'CZK', 1, i.exchange_rate), 1)), 0)
               FROM invoices i
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.status = 'paid'
                AND i.paid_at IS NOT NULL
                AND i.invoice_type IN ('invoice', 'credit_note', 'tax_document')
                AND COALESCE(i.income_tax_exempt, 0) = 0
                AND DATE_FORMAT(i.paid_at, '%Y-%m') = ?"
        );
        $stmt->execute([$supplierId, $ym]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Costs for a specific month (paid received invoices, 'YYYY-MM', cash basis).
     * Same convention as PurchaseSummaryAction::advanceCostExclude() — a paid
     * advance matched with a settlement invoice must not be counted twice.
     */
    public function monthExpenses(int $supplierId, string $ym): float
    {
        $col = VatStatusSql::amount('pi');
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM({$col} * COALESCE(IF(cur.code = 'CZK', 1, pi.exchange_rate), 1)), 0)
               FROM purchase_invoices pi
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.status = 'paid'
                AND pi.paid_at IS NOT NULL
                AND DATE_FORMAT(pi.paid_at, '%Y-%m') = ?
                AND NOT (COALESCE(pi.document_kind, '') = 'advance'
                     AND EXISTS (SELECT 1 FROM purchase_invoices adv_s
                                 WHERE adv_s.advance_purchase_invoice_id = pi.id))"
        );
        $stmt->execute([$supplierId, $ym]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Years for which paid invoices exist (for the year switcher).
     * @return list<int>
     */
    public function incomeYears(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT YEAR(paid_at) AS y FROM invoices
              WHERE supplier_id = ? AND status = 'paid' AND paid_at IS NOT NULL
           ORDER BY y DESC"
        );
        $stmt->execute([$supplierId]);
        return array_map(static fn ($r) => (int) $r['y'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Preschool placement expenses per child (§ 35bd ZDP) as a list of non-negative amounts, from a list or the
     * stored JSON.
     *
     * @return list<float>
     */
    public static function childcareList(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        return is_array($value)
            ? array_map(static fn ($v): float => max(0.0, round((float) $v, 2)), array_values($value))
            : [];
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function cast(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['supplier_id'] = (int) $r['supplier_id'];
        $r['year'] = (int) $r['year'];
        $r['activity_rate'] = (int) $r['activity_rate'];
        $r['use_actual_expenses'] = (bool) $r['use_actual_expenses'];
        $r['actual_expenses'] = (float) $r['actual_expenses'];
        $r['is_secondary'] = (bool) $r['is_secondary'];
        $r['spouse_credit'] = (bool) $r['spouse_credit'];
        $r['children_count'] = (int) $r['children_count'];
        $r['student_months'] = (int) $r['student_months'];
        $r['childcare_expenses'] = self::childcareList($r['childcare_expenses']);
        $r['sales_records_first_year'] = (bool) $r['sales_records_first_year'];
        $r['mortgage_interest'] = (float) $r['mortgage_interest'];
        $r['pension_contrib'] = (float) $r['pension_contrib'];
        $r['life_insurance'] = (float) $r['life_insurance'];
        $r['donations'] = (float) $r['donations'];
        return $r;
    }
}
