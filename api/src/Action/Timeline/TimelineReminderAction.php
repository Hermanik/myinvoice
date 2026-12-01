<?php

declare(strict_types=1);

namespace MyInvoice\Action\Timeline;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\TimelineReminderRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Timeline\Reminder\TimelineReminderService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * "Upozornění e-mailem" of the obligations timeline — the settings of the signed-in user only:
 *
 *   GET  /api/timeline/reminders        {enabled, lead_days, weekly_overview, email, available}
 *   PUT  /api/timeline/reminders        {enabled?, lead_days?, weekly_overview?}
 *   POST /api/timeline/reminders/test   sends today's digest of the current supplier to the user, records nothing
 *
 * No endpoint takes a user id: nobody, an administrator included, can subscribe someone else. Session only, admin and
 * accountant, like the rest of the timeline.
 */
final class TimelineReminderAction
{
    public function __construct(
        private readonly TimelineReminderRepository $repo,
        private readonly TimelineReminderService $reminders,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly LoggerInterface $log,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        if (($denied = $this->guard($request, $response)) !== null) {
            return $denied;
        }
        return Json::ok($response, $this->state($this->userId($request)));
    }

    public function save(Request $request, Response $response): Response
    {
        if (($denied = $this->guard($request, $response, write: true)) !== null) {
            return $denied;
        }
        $userId = $this->userId($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $data = array_replace($this->repo->settings($userId), array_intersect_key($body, TimelineReminderRepository::DEFAULT_SETTINGS));

        $max = TimelineReminderService::MAX_LEAD_DAYS;
        $lead = filter_var($data['lead_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($lead === false) {
            $fields = ['lead_days' => ["Počet dní musí být číslo od 1 do $max."]];
            return Json::error($response, 'validation_failed', 'Validace selhala', 422, ['fields' => $fields]);
        }
        $enabled = filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);
        $weekly = filter_var($data['weekly_overview'], FILTER_VALIDATE_BOOLEAN);

        $this->repo->saveSettings($userId, $enabled, $lead, $weekly);
        $this->logger->log(
            'timeline.reminders_saved',
            $userId,
            'user',
            $userId,
            ['enabled' => $enabled, 'lead_days' => $lead, 'weekly_overview' => $weekly],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
            SupplierGuard::currentId($request),
        );
        return Json::ok($response, $this->state($userId));
    }

    public function test(Request $request, Response $response): Response
    {
        if (($denied = $this->guard($request, $response, write: true)) !== null) {
            return $denied;
        }
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::error($response, 'not_found', 'Supplier nenalezen.', 404);
        }
        try {
            $sent = $this->reminders->sendTest($this->userId($request), $supplierId, new \DateTimeImmutable('today'));
        } catch (\Throwable $e) {
            $this->log->warning('timeline.reminder_test_failed', ['error' => $e->getMessage()]);
            return Json::error($response, 'mail_failed', 'Zkušební e-mail se nepodařilo odeslat. Zkontrolujte nastavení odesílání pošty.', 502);
        }
        return Json::ok($response, $sent);
    }

    /** @return array<string,mixed> */
    private function state(int $userId): array
    {
        return $this->repo->settings($userId) + [
            'email'     => $this->repo->recipient($userId)['email'] ?? '',
            'available' => $this->repo->isAvailable(),
        ];
    }

    private function userId(Request $request): int
    {
        return (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
    }

    private function guard(Request $request, Response $response, bool $write = false): ?Response
    {
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        if (!in_array($user['role'] ?? '', ['admin', 'accountant'], true) || $this->userId($request) <= 0) {
            return Json::error($response, 'forbidden', 'Pro tuto akci nemáš oprávnění.', 403);
        }
        if ($write && !$this->repo->isAvailable()) {
            return Json::error($response, 'migration_required', 'Upozornění nejsou dostupná — spusťte databázové migrace (php api/bin/migrate.php).', 409);
        }
        return null;
    }
}
