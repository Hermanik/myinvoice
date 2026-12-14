-- Tax credits Act 180/2026 Sb. adds from the 2027 tax period — fork-private migration, 9xxx range.
--
--   student_months             months of the year at whose start the taxpayer was a student (§ 35bc ZDP); the credit
--                              counts 1/12 for each of them
--   childcare_expenses         JSON list, one amount per dependent child (in the order of `children_count`): the
--                              proven expenses for placing the child in a preschool facility (§ 35bd ZDP), meals
--                              excluded; each child is capped at the minimum wage
--   sales_records_first_year   the first tax period in which the taxpayer recorded a sale under the sales records
--                              act (§ 35be ZDP)
--
-- Idempotence: ADD COLUMN IF NOT EXISTS. Re-run safe.

SET NAMES utf8mb4;

ALTER TABLE tax_profiles
    ADD COLUMN IF NOT EXISTS student_months TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER children_count,
    ADD COLUMN IF NOT EXISTS childcare_expenses JSON NULL AFTER student_months,
    ADD COLUMN IF NOT EXISTS sales_records_first_year TINYINT(1) NOT NULL DEFAULT 0 AFTER childcare_expenses;
