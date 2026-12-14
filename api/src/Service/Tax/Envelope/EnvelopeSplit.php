<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Envelope;

/**
 * How much of an incoming payment to set aside, in whole crowns:
 *
 *   VAT    the VAT of the paid document in proportion to the payment (VAT / total of the document × payment), so a
 *          partial payment carries its part and a document without VAT (a non-payer's, reverse charge) carries none.
 *   Tax    a share of the payment base (payment - VAT): `tax_rate_low` % of the part that keeps the income of the
 *          payment year at or below `income_threshold`, `tax_rate_high` % of the part above it. Income exempt from
 *          income tax carries no tax.
 *   Rest   what is left for the owner.
 *
 * Pure function, no database: the caller supplies the income of the year before the payment.
 */
final class EnvelopeSplit
{
    /**
     * @param float $amount      the payment in CZK
     * @param float $vatShare    VAT / total including VAT of the paid document (0 for a document without VAT)
     * @param float $incomeBefore income of the payment year before this payment, CZK without VAT
     * @param array{tax_rate_low: float, tax_rate_high: float, income_threshold: float} $settings
     * @return array{
     *   amount: float, vat: int, base: float, tax: int, rest: float, income_before: float, income_after: float,
     *   parts: list<array{base: float, rate: float}>
     * }
     */
    public static function compute(float $amount, float $vatShare, float $incomeBefore, array $settings, bool $taxExempt = false): array
    {
        $amount = round($amount, 2);
        $base = self::base($amount, $vatShare);
        $vat = (int) round($amount - $base);

        $parts = [];
        if (!$taxExempt && $base > 0) {
            $room = max(0.0, (float) $settings['income_threshold'] - max(0.0, $incomeBefore));
            $below = round(min($base, $room), 2);
            $above = round($base - $below, 2);
            if ($below > 0) {
                $parts[] = ['base' => $below, 'rate' => (float) $settings['tax_rate_low']];
            }
            if ($above > 0) {
                $parts[] = ['base' => $above, 'rate' => (float) $settings['tax_rate_high']];
            }
        }
        $tax = (int) round(array_sum(array_map(static fn (array $p): float => $p['base'] * $p['rate'] / 100, $parts)));

        return [
            'amount'        => $amount,
            'vat'           => $vat,
            'base'          => $base,
            'tax'           => $tax,
            'rest'          => round($amount - $vat - $tax, 2),
            'income_before' => round($incomeBefore, 2),
            'income_after'  => round($incomeBefore + ($taxExempt ? 0.0 : $base), 2),
            'parts'         => $parts,
        ];
    }

    /** The payment without its VAT part. */
    public static function base(float $amount, float $vatShare): float
    {
        $vatShare = max(0.0, min(1.0, $vatShare));
        return round($amount - $amount * $vatShare, 2);
    }
}
