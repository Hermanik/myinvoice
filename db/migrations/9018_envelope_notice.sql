-- "How much to set aside" e-mail after an incoming payment — fork-private migration, 9xxx range.
--
--   envelope_notice_settings              per supplier: whether the e-mail is sent, to whom, and the share of a payment
--                                         (its base without VAT) that goes to the tax envelope: `tax_rate_low` until
--                                         the income of the payment year reaches `income_threshold`, `tax_rate_high`
--                                         above it. The VAT envelope always gets the VAT of the paid document.
--                                         A supplier without a row gets nothing: the e-mail is opt-in.
--   invoice_payments.envelope_notice_sent_at
--                                         when the e-mail of the payment went out, so a payment is announced once.
--
-- Defaults: 15 % is roughly the marginal income tax + social + health insurance of a self-employed person with 60 %
-- flat-rate expenses (15 % tax + 29.2 % × 55 % + 13.5 % × 50 % of a 40 % profit); 38 % is the marginal rate once the
-- flat-rate expenses hit their cap (2 000 000 CZK of income at 60 %, § 7(7) ZDP), where every extra crown is profit.
--
-- Idempotence: CREATE TABLE IF NOT EXISTS + ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS envelope_notice_settings (
    supplier_id      INT UNSIGNED NOT NULL PRIMARY KEY,
    enabled          TINYINT(1) NOT NULL DEFAULT 0,
    recipient        VARCHAR(190) NULL COMMENT 'The only address the e-mail goes to',
    tax_rate_low     DECIMAL(5,2) NOT NULL DEFAULT 15.00 COMMENT '% of the payment base below income_threshold',
    tax_rate_high    DECIMAL(5,2) NOT NULL DEFAULT 38.00 COMMENT '% of the payment base above income_threshold',
    income_threshold DECIMAL(12,2) NOT NULL DEFAULT 2000000.00 COMMENT 'Income of the payment year (CZK) where the high rate starts',
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_envelope_notice_settings_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE invoice_payments
    ADD COLUMN IF NOT EXISTS envelope_notice_sent_at TIMESTAMP NULL DEFAULT NULL;
