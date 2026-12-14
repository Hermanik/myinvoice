<?php

declare(strict_types=1);

namespace MyInvoice\Action\Tax;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\EnvelopeNoticeRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Settings of the "how much to set aside" e-mail of the current supplier (admin only, RoleMiddleware fallback):
 *
 *   GET  /api/settings/envelope-notice        {enabled, recipient, tax_rate_low, tax_rate_high, income_threshold, available}
 *   PUT  /api/settings/envelope-notice        the same fields, all optional
 *   POST /api/settings/envelope-notice/test   the e-mail of the latest payment (or a sample) to the recipient, records nothing
 */
final class EnvelopeNoticeAction
{
    public function __construct(
        private readonly EnvelopeNoticeRepository $repo,
        private readonly EnvelopeNoticeService $notices,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }
        return Json::ok($response, $this->state($supplierId));
    }

    public function save(Request $request, Response $response): Response
    {
        if (($denied = $this->guard($request, $response)) !== null) {
            return $denied;
        }
        $supplierId = SupplierGuard::currentId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $data = array_replace($this->repo->settings($supplierId), array_intersect_key($body, EnvelopeNoticeRepository::DEFAULT_SETTINGS));

        $fields = [];
        $recipient = trim((string) $data['recipient']);
        if ($recipient !== '' && (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false || mb_strlen($recipient) > 190)) {
            $fields['recipient'] = ['Zadejte platnou e-mailovou adresu.'];
        }
        $enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);
        if ($enabled && $recipient === '') {
            $fields['recipient'] = ['Bez adresy příjemce nejde e-mail zapnout.'];
        }
        $rates = [];
        foreach (['tax_rate_low', 'tax_rate_high'] as $key) {
            $rate = filter_var($data[$key], FILTER_VALIDATE_FLOAT);
            if ($rate === false || $rate < 0 || $rate > 100) {
                $fields[$key] = ['Sazba musí být číslo od 0 do 100 %.'];
            }
            $rates[$key] = $rate === false ? 0.0 : round($rate, 2);
        }
        $threshold = filter_var($data['income_threshold'], FILTER_VALIDATE_FLOAT);
        if ($threshold === false || $threshold < 0 || $threshold > 9999999999.99) {
            $fields['income_threshold'] = ['Hranice příjmů musí být kladné číslo.'];
        }
        if ($fields !== []) {
            return Json::error($response, 'validation_failed', 'Validace selhala', 422, ['fields' => $fields]);
        }

        $settings = [
            'enabled' => $enabled, 'recipient' => $recipient,
            'tax_rate_low' => $rates['tax_rate_low'], 'tax_rate_high' => $rates['tax_rate_high'],
            'income_threshold' => round((float) $threshold, 2),
        ];
        $this->repo->saveSettings($supplierId, $settings);
        $userId = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        $this->logger->log(
            'supplier.envelope_notice_saved',
            $userId ?: null,
            'supplier',
            $supplierId,
            $settings,
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            $supplierId,
        );
        return Json::ok($response, $this->state($supplierId));
    }

    public function test(Request $request, Response $response): Response
    {
        if (($denied = $this->guard($request, $response)) !== null) {
            return $denied;
        }
        $supplierId = SupplierGuard::currentId($request);
        if ($this->repo->settings($supplierId)['recipient'] === '') {
            return Json::error($response, 'no_recipient', 'Nejdřív uložte adresu příjemce.', 409);
        }
        try {
            $sent = $this->notices->sendTest($supplierId);
        } catch (\Throwable $e) {
            $this->log->warning('envelope_notice.test_failed', ['error' => $e->getMessage()]);
            return Json::error($response, 'mail_failed', 'Zkušební e-mail se nepodařilo odeslat. Zkontrolujte nastavení odesílání pošty.', 502);
        }
        return Json::ok($response, $sent);
    }

    /** @return array<string,mixed> */
    private function state(int $supplierId): array
    {
        return $this->repo->settings($supplierId) + ['available' => $this->repo->isAvailable()];
    }

    private function guard(Request $request, Response $response): ?Response
    {
        if (SupplierGuard::currentId($request) <= 0) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }
        if (!$this->repo->isAvailable()) {
            return Json::error($response, 'migration_required', 'Funkce není dostupná — spusťte databázové migrace (php api/bin/migrate.php).', 409);
        }
        return null;
    }
}
