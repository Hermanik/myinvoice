<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Persistence of the "how much to set aside" e-mail (migration 9018): the per-supplier settings and the mark that a
 * payment was announced.
 */
final class EnvelopeNoticeRepository
{
    public const DEFAULT_SETTINGS = [
        'enabled'          => false,
        'recipient'        => '',
        'tax_rate_low'     => 15.0,
        'tax_rate_high'    => 38.0,
        'income_threshold' => 2000000.0,
    ];

    public function __construct(private readonly Connection $db) {}

    /** False before migration 9018 ran. */
    public function isAvailable(): bool
    {
        return $this->db->hasTable('envelope_notice_settings');
    }

    /** @return array{enabled: bool, recipient: string, tax_rate_low: float, tax_rate_high: float, income_threshold: float} */
    public function settings(int $supplierId): array
    {
        if (!$this->isAvailable()) {
            return self::DEFAULT_SETTINGS;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT enabled, recipient, tax_rate_low, tax_rate_high, income_threshold FROM envelope_notice_settings WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return self::DEFAULT_SETTINGS;
        }
        return [
            'enabled'          => (bool) $row['enabled'],
            'recipient'        => (string) ($row['recipient'] ?? ''),
            'tax_rate_low'     => (float) $row['tax_rate_low'],
            'tax_rate_high'    => (float) $row['tax_rate_high'],
            'income_threshold' => (float) $row['income_threshold'],
        ];
    }

    /** @param array{enabled: bool, recipient: string, tax_rate_low: float, tax_rate_high: float, income_threshold: float} $s */
    public function saveSettings(int $supplierId, array $s): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO envelope_notice_settings (supplier_id, enabled, recipient, tax_rate_low, tax_rate_high, income_threshold)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), recipient = VALUES(recipient), tax_rate_low = VALUES(tax_rate_low),
                                     tax_rate_high = VALUES(tax_rate_high), income_threshold = VALUES(income_threshold)'
        )->execute([
            $supplierId, (int) $s['enabled'], $s['recipient'] !== '' ? $s['recipient'] : null,
            $s['tax_rate_low'], $s['tax_rate_high'], $s['income_threshold'],
        ]);
    }

    /**
     * The payment with what the e-mail needs from its document and client.
     *
     * @return array<string,mixed>|null
     */
    public function payment(int $paymentId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.id, p.supplier_id, p.invoice_id, p.paid_on, p.amount, p.source, p.envelope_notice_sent_at,
                    i.varsymbol, i.invoice_type, i.status, i.paid_at, i.total_with_vat, i.total_without_vat,
                    i.exchange_rate, COALESCE(i.income_tax_exempt, 0) AS income_tax_exempt,
                    cur.code AS currency, c.company_name AS client_name
               FROM invoice_payments p
               JOIN invoices i ON i.id = p.invoice_id
          LEFT JOIN currencies cur ON cur.id = i.currency_id
          LEFT JOIN clients c ON c.id = i.client_id
              WHERE p.id = ?"
        );
        $stmt->execute([$paymentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The most recent payment of the supplier (the test e-mail shows it), or null. */
    public function latestPaymentId(int $supplierId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM invoice_payments WHERE supplier_id = ? ORDER BY paid_on DESC, id DESC LIMIT 1'
        );
        $stmt->execute([$supplierId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Marks the payment as announced; false when it already was (another run got there first). */
    public function claim(int $paymentId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE invoice_payments SET envelope_notice_sent_at = NOW() WHERE id = ? AND envelope_notice_sent_at IS NULL'
        );
        $stmt->execute([$paymentId]);
        return $stmt->rowCount() === 1;
    }

    /** Takes the mark back after a failed send, so the payment can be announced again. */
    public function release(int $paymentId): void
    {
        $this->db->pdo()->prepare('UPDATE invoice_payments SET envelope_notice_sent_at = NULL WHERE id = ?')->execute([$paymentId]);
    }
}
