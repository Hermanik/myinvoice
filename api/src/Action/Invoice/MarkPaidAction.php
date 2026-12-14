<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mail\PaymentThanksMailer;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService;
use MyInvoice\Service\Validation\InvoiceAmountPolicy;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class MarkPaidAction
{
    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly StatsRecomputer $stats,
        private readonly InvoicePdfRenderer $pdf,
        private readonly PaymentThanksMailer $paymentThanks,
        private readonly InvoicePaymentService $payments,
        private readonly EnvelopeNoticeService $envelopeNotice,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }
        if (!in_array($invoice['status'], ['issued', 'sent', 'reminded'], true)) {
            return Json::error($response, 'invalid_state', 'Lze označit jako zaplacené jen vystavenou nebo odeslanou fakturu.', 409);
        }
        if (!InvoiceAmountPolicy::canBeMarkedPaid($invoice)) {
            return Json::error($response, 'invalid_amount', InvoiceAmountPolicy::NON_POSITIVE_MARK_PAID_MESSAGE, 409);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $paidAt = (string) ($body['paid_at'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidAt)) {
            return Json::error($response, 'invalid_date', 'Neplatné datum.', 400);
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);

        // Mark-paid = shortcut for "payment of the remaining amount" (#89) — the payment records
        // stay consistent (paid_total = amount_to_pay) and the marking can be reverted
        // by deleting the payment. Status flip + PDF invalidation + stats are handled by the service.
        $remaining = round((float) ($invoice['amount_to_pay'] ?? 0) - (float) ($invoice['paid_total'] ?? 0), 2);
        $recorded = null;
        if ($remaining > 0) {
            try {
                $recorded = $this->payments->recordPayment($id, $remaining, $paidAt, [
                    'source'     => 'mark_paid',
                    'created_by' => (int) ($user['id'] ?? 0),
                ]);
            } catch (\RuntimeException $e) {
                return Json::error($response, 'invalid_payment', $e->getMessage(), 409);
            }
        } else {
            // Final document fully covered by an advance (amount_to_pay <= 0) — no payment
            // took place, only a bookkeeping flip (original behaviour).
            $this->db->pdo()->prepare(
                'UPDATE invoices SET status = "paid", paid_at = ? WHERE id = ?'
            )->execute([$paidAt, $id]);

            // The cached PDF has the status embedded (UHRAZENO stamp, QR skip) — without invalidation the
            // old file with the payment request would be served even after marking as paid.
            $this->pdf->invalidate($id, 'invalidate_mark_paid');
            $this->stats->recomputeForInvoiceId($id);
        }

        if ($recorded !== null) {
            $this->envelopeNotice->notifyPayment($recorded['payment_id']);
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('invoice.paid', $user['id'] ?? null, 'invoice', $id, [
            'paid_at' => $paidAt,
        ], $ip, $request->getHeaderLine('User-Agent'));

        // Optional thank-you e-mail for the payment (issue #57) — only if the user ticked it.
        // A send failure must not undo marking as paid; the service returns the result.
        $thanks = null;
        if (!empty($body['send_payment_thanks'])) {
            $trigger = ($body['thanks_trigger'] ?? '') === 'bulk' ? 'bulk' : 'manual';
            $thanks = $this->paymentThanks->sendForInvoice(
                $id,
                $trigger,
                $user['id'] ?? null,
                $ip,
                $request->getHeaderLine('User-Agent'),
                requireUnsent: false,
            );
        }

        $result = $this->repo->find($id);
        $result['payment_thanks'] = $thanks; // null = not sent
        return Json::ok($response, $result);
    }
}
