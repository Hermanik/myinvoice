<?php

declare(strict_types=1);

namespace MyInvoice\Action\Invoice;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mail\PaymentThanksMailer;
use MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/invoices/{id}/payments — records a (partial) payment (#89).
 *
 * Body: amount (required, in the invoice currency), paid_on (default today), variable_symbol,
 * bank_reference, note, send_payment_thanks (only if the payment settles the document).
 *
 * If the sum of payments covers the amount to pay (tolerance 0.05), the invoice is marked
 * as paid (paid_at = date of the last payment) — same behaviour as mark-paid.
 */
final class CreatePaymentAction
{
    public function __construct(
        private readonly InvoiceRepository $repo,
        private readonly InvoicePaymentService $payments,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly PaymentThanksMailer $paymentThanks,
        private readonly EnvelopeNoticeService $envelopeNotice,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $invoice = $this->repo->find($id);
        if (!SupplierGuard::owns($request, $invoice)) {
            return Json::error($response, 'not_found', 'Faktura nenalezena.', 404);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        if (!isset($body['amount']) || !is_numeric($body['amount'])) {
            return Json::error($response, 'invalid_amount', 'Částka platby je povinná.', 400);
        }
        $amount = (float) $body['amount'];
        $paidOn = (string) ($body['paid_on'] ?? date('Y-m-d'));

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);

        try {
            $result = $this->payments->recordPayment($id, $amount, $paidOn, [
                'variable_symbol' => $body['variable_symbol'] ?? null,
                'bank_reference'  => $body['bank_reference'] ?? null,
                'note'            => $body['note'] ?? null,
                'source'          => 'manual',
                'created_by'      => (int) ($user['id'] ?? 0),
            ]);
        } catch (\RuntimeException $e) {
            return Json::error($response, 'invalid_payment', $e->getMessage(), 409);
        }

        $this->envelopeNotice->notifyPayment($result['payment_id']);

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('invoice.payment_added', $user['id'] ?? null, 'invoice', $id, [
            'payment_id' => $result['payment_id'],
            'amount'     => round($amount, 2),
            'paid_on'    => $paidOn,
            'remaining'  => $result['remaining'],
        ], $ip, $request->getHeaderLine('User-Agent'));

        // The thank-you e-mail only makes sense once fully paid — it is not sent for a partial payment.
        $thanks = null;
        if ($result['became_paid'] && !empty($body['send_payment_thanks'])) {
            $thanks = $this->paymentThanks->sendForInvoice(
                $id,
                'manual',
                $user['id'] ?? null,
                $ip,
                $request->getHeaderLine('User-Agent'),
                requireUnsent: false,
            );
        }

        $fresh = $this->repo->find($id);
        return Json::ok($response, [
            'invoice'        => $fresh,
            'payments'       => $this->payments->listFor($id),
            'payment'        => $this->payments->findPayment($result['payment_id']),
            'became_paid'    => $result['became_paid'],
            'remaining'      => $result['remaining'],
            'payment_thanks' => $thanks,
        ]);
    }
}
