<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Envelope;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\EnvelopeNoticeRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Mail\Mailer;
use Psr\Log\LoggerInterface;

/**
 * The "how much to set aside" e-mail: after an incoming payment of an issued invoice or proforma is recorded (matched
 * to a bank transaction automatically or by hand, entered by hand, or the invoice marked paid), the supplier's own
 * address learns how much of it goes to the VAT envelope and how much to the tax envelope ({@see EnvelopeSplit}).
 *
 * Opt-in per supplier, sent to the configured recipient only (never to the client), at most once per payment.
 * Callers invoke {@see notifyPayment()} after their transaction committed; it never throws.
 */
final class EnvelopeNoticeService
{
    public const TEMPLATE = 'envelope_notice';
    private const LOCAL_CURRENCY = 'CZK';

    /** The test e-mail of a supplier without any payment: Mountain-Lift-like 120 000 CZK + 21 % VAT. */
    private const SAMPLE_AMOUNT = 145200.0;
    private const SAMPLE_VAT_SHARE = 21 / 121;

    public function __construct(
        private readonly EnvelopeNoticeRepository $repo,
        private readonly TaxProfileRepository $profiles,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * @return array{status: 'sent'|'skipped'|'failed', reason?: string, to?: string}
     */
    public function notifyPayment(int $paymentId): array
    {
        try {
            if (!$this->repo->isAvailable()) {
                return ['status' => 'skipped', 'reason' => 'migration_required'];
            }
            $payment = $this->repo->payment($paymentId);
            if ($payment === null) {
                return ['status' => 'skipped', 'reason' => 'not_found'];
            }
            $settings = $this->repo->settings((int) $payment['supplier_id']);
            if (!$settings['enabled']) {
                return ['status' => 'skipped', 'reason' => 'disabled'];
            }
            if ($settings['recipient'] === '') {
                return ['status' => 'skipped', 'reason' => 'no_recipient'];
            }
            if (!$this->repo->claim($paymentId)) {
                return ['status' => 'skipped', 'reason' => 'already_sent'];
            }
            $vars = $this->compose($payment, $settings);
            try {
                $this->mailer->sendTemplate(self::TEMPLATE, 'cs', [$settings['recipient']], $vars);
            } catch (\Throwable $e) {
                $this->repo->release($paymentId);
                throw $e;
            }
            return ['status' => 'sent', 'to' => $settings['recipient']];
        } catch (\Throwable $e) {
            $this->log->warning('envelope_notice.failed', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
            return ['status' => 'failed', 'reason' => $e->getMessage()];
        }
    }

    /**
     * What the e-mail of a payment says, without sending it (the CLI dry run).
     *
     * @return array<string,mixed>
     */
    public function preview(int $paymentId): array
    {
        $payment = $this->repo->payment($paymentId) ?? throw new \RuntimeException("Payment $paymentId not found.");
        return $this->compose($payment, $this->repo->settings((int) $payment['supplier_id']));
    }

    /**
     * The "send a test e-mail" button and the CLI `--send`: the e-mail of the given payment (default: the supplier's
     * latest one, or a sample when there is none) to the configured recipient, marked as a test. Nothing is recorded.
     *
     * @return array{to: string, subject: string}
     */
    public function sendTest(int $supplierId, ?int $paymentId = null): array
    {
        $settings = $this->repo->settings($supplierId);
        if ($settings['recipient'] === '') {
            throw new \RuntimeException('No recipient is set.');
        }
        $paymentId ??= $this->repo->latestPaymentId($supplierId);
        $payment = $paymentId !== null ? $this->repo->payment($paymentId) : null;
        if ($payment !== null && (int) $payment['supplier_id'] !== $supplierId) {
            throw new \RuntimeException("Payment $paymentId belongs to another supplier.");
        }
        $vars = $payment !== null ? $this->compose($payment, $settings) : $this->sample($supplierId, $settings);
        $vars['subject'] = '[Zkouška] ' . $vars['subject'];
        $vars['is_test'] = true;
        $this->mailer->sendTemplate(self::TEMPLATE, 'cs', [$settings['recipient']], $vars);
        return ['to' => $settings['recipient'], 'subject' => $vars['subject']];
    }

    /**
     * @param array<string,mixed> $p {@see EnvelopeNoticeRepository::payment()}
     * @param array{tax_rate_low: float, tax_rate_high: float, income_threshold: float} $settings
     * @return array<string,mixed>
     */
    private function compose(array $p, array $settings): array
    {
        $currency = (string) ($p['currency'] ?: self::LOCAL_CURRENCY);
        $rate = $currency === self::LOCAL_CURRENCY ? 1.0 : ((float) $p['exchange_rate'] ?: 1.0);
        $amount = round((float) $p['amount'] * $rate, 2);
        $total = (float) $p['total_with_vat'];
        $vatShare = $total > 0 ? ($total - (float) $p['total_without_vat']) / $total : 0.0;
        $year = (int) substr((string) $p['paid_on'], 0, 4);
        $exempt = (bool) $p['income_tax_exempt'];

        // The income of the year counts a paid invoice whole (TaxProfileRepository::annualIncome()); this payment is in
        // it when it settled the invoice in its own year, and must not count twice.
        $income = $this->profiles->annualIncome((int) $p['supplier_id'], $year);
        $counted = !$exempt && ($p['status'] ?? '') === 'paid' && $p['invoice_type'] !== 'proforma'
            && substr((string) ($p['paid_at'] ?? ''), 0, 4) === (string) $year;
        $incomeBefore = max(0.0, $income - ($counted ? EnvelopeSplit::base($amount, $vatShare) : 0.0));
        $split = EnvelopeSplit::compute($amount, $vatShare, $incomeBefore, $settings, $exempt);

        return $this->variables($split, $settings, $year, [
            'invoice_id'      => (int) $p['invoice_id'],
            'varsymbol'       => (string) $p['varsymbol'],
            'is_proforma'     => $p['invoice_type'] === 'proforma',
            'client'          => (string) ($p['client_name'] ?? ''),
            'paid_on'         => (string) $p['paid_on'],
            'source'          => (string) $p['source'],
            'original'        => $currency !== self::LOCAL_CURRENCY ? self::money((float) $p['amount'], $currency) : null,
            'tax_exempt'      => $exempt,
        ]);
    }

    /** @param array{tax_rate_low: float, tax_rate_high: float, income_threshold: float} $settings @return array<string,mixed> */
    private function sample(int $supplierId, array $settings): array
    {
        $today = new \DateTimeImmutable('today');
        $year = (int) $today->format('Y');
        $split = EnvelopeSplit::compute(self::SAMPLE_AMOUNT, self::SAMPLE_VAT_SHARE, $this->profiles->annualIncome($supplierId, $year), $settings);
        return $this->variables($split, $settings, $year, [
            'invoice_id' => null, 'varsymbol' => 'UKÁZKA', 'is_proforma' => false, 'client' => 'Ukázkový klient',
            'paid_on' => $today->format('Y-m-d'), 'source' => 'sample', 'original' => null, 'tax_exempt' => false,
        ]);
    }

    /**
     * @param array<string,mixed> $split {@see EnvelopeSplit::compute()}
     * @param array{tax_rate_low: float, tax_rate_high: float, income_threshold: float} $settings
     * @param array<string,mixed> $doc
     * @return array<string,mixed>
     */
    private function variables(array $split, array $settings, int $year, array $doc): array
    {
        $appUrl = rtrim((string) $this->config->get('app.url', ''), '/');
        $amount = self::money($split['amount']);
        $vat = self::money($split['vat']);
        $tax = self::money($split['tax']);

        return [
            'subject'   => "Z platby $amount odlož: DPH $vat, daně $tax (faktura {$doc['varsymbol']})",
            'is_test'   => false,
            'varsymbol' => $doc['varsymbol'],
            'document'  => $doc['is_proforma'] ? 'zálohovou fakturu' : 'fakturu',
            'client'    => $doc['client'],
            'paid_on'   => (new \DateTimeImmutable($doc['paid_on']))->format('j. n. Y'),
            'source'    => match ($doc['source']) {
                'bank'      => 'spárováno s bankovní platbou',
                'mark_paid' => 'označeno jako zaplacené ručně',
                'sample'    => 'ukázka (zatím žádná platba)',
                default     => 'zaevidováno ručně',
            },
            'amount'    => $amount,
            'original'  => $doc['original'],
            'vat'       => $vat,
            'has_vat'   => $split['vat'] > 0,
            'tax'       => $tax,
            'tax_exempt'=> $doc['tax_exempt'],
            'tax_parts' => array_map(static fn (array $part): string => self::percent($part['rate']) . ' z ' . self::money($part['base']), $split['parts']),
            'rest'      => self::money($split['rest']),
            'year'      => $year,
            'income_before' => self::money($split['income_before']),
            'income_after'  => self::money($split['income_after']),
            'threshold'     => self::money($settings['income_threshold']),
            'over_threshold'=> $split['income_after'] > $settings['income_threshold'],
            'rate_low'      => self::percent($settings['tax_rate_low']),
            'rate_high'     => self::percent($settings['tax_rate_high']),
            'invoice_link'  => $appUrl !== '' && $doc['invoice_id'] !== null ? "$appUrl/invoices/{$doc['invoice_id']}" : '',
            'settings_link' => $appUrl !== '' ? "$appUrl/admin/settings#envelope-notice" : '',
        ];
    }

    /** "25 200 Kč"; haléře only when there are some. */
    private static function money(float|int $value, string $currency = self::LOCAL_CURRENCY): string
    {
        $decimals = abs($value - round($value)) >= 0.005 ? 2 : 0;
        $label = $currency === self::LOCAL_CURRENCY ? 'Kč' : $currency;
        return number_format((float) $value, $decimals, ',', ' ') . ' ' . $label;
    }

    private static function percent(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, ',', ''), '0'), ',') . ' %';
    }
}
