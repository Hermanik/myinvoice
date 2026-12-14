<?php

declare(strict_types=1);

/**
 * MyInvoice.cz — envelope-notice
 *
 * Shows (or test-sends) the "how much to set aside" e-mail of a recorded incoming payment, see
 * MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService. Goes to the recipient set in the supplier's settings only, never
 * to the client, and records nothing: the real e-mail of a payment is sent when the payment is recorded.
 *
 * Usage:
 *   php api/bin/envelope-notice.php --payment=123          # print the e-mail of payment 123, send nothing
 *   php api/bin/envelope-notice.php --payment=123 --send   # send it to the recipient as a test ("[Zkouška]")
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Repository\EnvelopeNoticeRepository;
use MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService;

$paymentId = 0;
$send = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--send') {
        $send = true;
    } elseif (preg_match('/^--payment=(\d+)$/', $arg, $m)) {
        $paymentId = (int) $m[1];
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\nUsage: envelope-notice.php --payment=ID [--send]\n");
        exit(2);
    }
}
if ($paymentId <= 0) {
    fwrite(STDERR, "Usage: envelope-notice.php --payment=ID [--send]\n");
    exit(2);
}

$container = Bootstrap::buildApp()->getContainer();
$repo = $container->get(EnvelopeNoticeRepository::class);
if (!$repo->isAvailable()) {
    fwrite(STDERR, "The envelope notice needs migration 9018: php api/bin/migrate.php\n");
    exit(1);
}
$payment = $repo->payment($paymentId);
if ($payment === null) {
    fwrite(STDERR, "Payment {$paymentId} not found.\n");
    exit(1);
}
$service = $container->get(EnvelopeNoticeService::class);
$settings = $repo->settings((int) $payment['supplier_id']);
$vars = $service->preview($paymentId);

echo "Subject:   {$vars['subject']}\n";
echo "Recipient: " . ($settings['recipient'] !== '' ? $settings['recipient'] : '(none)') . ($settings['enabled'] ? '' : ' — e-mail is switched off') . "\n";
echo "Payment:   {$vars['amount']} for {$vars['varsymbol']}" . ($vars['client'] !== '' ? " ({$vars['client']})" : '') . ", {$vars['paid_on']}, {$vars['source']}\n";
echo "VAT:       {$vars['vat']}\n";
echo "Tax:       {$vars['tax']}" . ($vars['tax_parts'] !== [] ? ' (' . implode(' + ', $vars['tax_parts']) . ')' : '') . "\n";
echo "Rest:      {$vars['rest']}\n";
echo "Income {$vars['year']}: {$vars['income_before']} -> {$vars['income_after']} (threshold {$vars['threshold']})\n";
echo 'Announced: ' . ($payment['envelope_notice_sent_at'] ?? 'not yet') . "\n";

if ($send) {
    $sent = $service->sendTest((int) $payment['supplier_id'], $paymentId);
    echo "Sent test e-mail to {$sent['to']}.\n";
}
