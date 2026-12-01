<?php

declare(strict_types=1);

namespace MyInvoice\Service\Timeline\Reminder;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TimelineReminderRepository;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use MyInvoice\Service\Timeline\ObligationTimelineService;

/**
 * E-mail reminders of the obligations timeline: at most one digest a day per subscribed user and supplier, listing the
 * items that entered a reminder stage ({@see ReminderStages}) and on Monday the overview of this week and the next.
 *
 * A stage is recorded only after its e-mail went out, so a failed send is retried by the next run. Users get a
 * supplier's reminders only while they may read its timeline (admin or accountant, user_suppliers membership).
 */
final class TimelineReminderService
{
    public const MAX_LEAD_DAYS = 30;
    public const TEMPLATE = 'timeline_reminder';
    private const ROLES = ['admin', 'accountant'];

    public function __construct(
        private readonly Connection $db,
        private readonly ObligationTimelineService $timeline,
        private readonly TimelineReminderRepository $repo,
        private readonly SupplierAccessResolver $access,
        private readonly ReminderDigest $digest,
        private readonly Mailer $mailer,
    ) {}

    /**
     * The daily run for $today. A dry run composes the same digests but neither sends nor records anything.
     *
     * @return array{
     *   date: string, dry_run: bool, locked: bool, sent: int, already_sent: int, errors: int,
     *   digests: list<array{user_id:int, email:string, role:string, locale:string, supplier_id:int, supplier:string, subject:string, sections:list<array<string,mixed>>}>,
     *   details: list<array{user_id:int, supplier_id:int, error:string}>
     * }
     */
    public function run(\DateTimeImmutable $today, bool $dryRun): array
    {
        $date = $today->format('Y-m-d');
        $report = [
            'date' => $date, 'dry_run' => $dryRun, 'locked' => false,
            'sent' => 0, 'already_sent' => 0, 'errors' => 0, 'digests' => [], 'details' => [],
        ];
        if (!$dryRun && !$this->repo->acquireRunLock()) {
            $report['locked'] = true;
            return $report;
        }

        try {
            $names = $this->supplierNames();
            $items = [];
            foreach ($this->repo->subscribers() as $user) {
                $suppliers = array_filter(
                    $this->access->suppliersFor($user['id'], $user['role']),
                    static fn (string $role): bool => in_array($role, self::ROLES, true),
                );
                foreach ($suppliers as $supplierId => $role) {
                    try {
                        if ($this->repo->digestSentOn($user['id'], $supplierId, $date)) {
                            $report['already_sent']++;
                            continue;
                        }
                        $items[$supplierId] ??= $this->items($supplierId, $today);
                        $pending = ReminderStages::pending(
                            $items[$supplierId],
                            $user['lead_days'],
                            $this->repo->sentStages($user['id'], $supplierId, $this->from($today)),
                        );
                        $weekly = $user['weekly_overview'] && $today->format('N') === '1' ? ReminderStages::weekly($items[$supplierId]) : [];
                        if ($pending === [] && $weekly === []) {
                            continue;
                        }
                        $digest = $this->digest->compose($pending, $weekly, $user['locale'], $supplierId, count($suppliers) > 1 ? $names[$supplierId] : null);
                        if (!$dryRun) {
                            $this->send($user, $digest, $names[$supplierId], $today);
                            $this->repo->recordDigest($user['id'], $supplierId, $date, array_map(
                                static fn (array $p): array => ['key' => $p['item']['key'], 'due_date' => $p['item']['due_date'], 'stage' => $p['stage']],
                                $pending,
                            ));
                            $report['sent']++;
                        }
                        $report['digests'][] = [
                            'user_id' => $user['id'], 'email' => $user['email'], 'role' => $role, 'locale' => $user['locale'],
                            'supplier_id' => $supplierId, 'supplier' => $names[$supplierId],
                            'subject' => $digest['subject'], 'sections' => $digest['sections'],
                        ];
                    } catch (\Throwable $e) {
                        $report['errors']++;
                        $report['details'][] = ['user_id' => $user['id'], 'supplier_id' => $supplierId, 'error' => $e->getMessage()];
                    }
                }
            }
        } finally {
            if (!$dryRun) {
                $this->repo->releaseRunLock();
            }
        }
        return $report;
    }

    /**
     * The "send a test e-mail" button: the digest the user would get today if nothing had been sent yet, with the weekly
     * overview whatever the weekday (when switched on). Sent even when empty, and nothing is recorded.
     *
     * @return array{to: string, subject: string, items: int}
     */
    public function sendTest(int $userId, int $supplierId, \DateTimeImmutable $today): array
    {
        $user = $this->repo->recipient($userId) ?? throw new \RuntimeException('User not found.');
        $settings = $this->repo->settings($userId);
        $items = $this->items($supplierId, $today);

        $digest = $this->digest->compose(
            ReminderStages::pending($items, $settings['lead_days']),
            $settings['weekly_overview'] ? ReminderStages::weekly($items) : [],
            $user['locale'],
            $supplierId,
        );
        $digest['subject'] = (TimelineTexts::locale($user['locale']) === 'en' ? '[Test] ' : '[Zkouška] ') . $digest['subject'];
        $this->send($user, $digest, $this->supplierNames()[$supplierId] ?? '', $today);

        $listed = array_merge(...array_column($digest['sections'], 'items'));
        return ['to' => $user['email'], 'subject' => $digest['subject'], 'items' => count(array_unique(array_column($listed, 'key')))];
    }

    /**
     * @param array{email:string, name:string, locale:string} $user
     * @param array{subject:string, sections:list<array<string,mixed>>, timelineLink:string} $digest
     */
    private function send(array $user, array $digest, string $supplierName, \DateTimeImmutable $today): void
    {
        $locale = TimelineTexts::locale($user['locale']);
        $this->mailer->sendTemplate(self::TEMPLATE, $locale, [$user['email']], $digest + [
            // `summary` is what an edited subject in the template settings can refer to.
            'summary'       => $digest['subject'],
            'name'          => $user['name'],
            'supplier_name' => $supplierName,
            'today'         => $today->format('Y-m-d'),
        ]);
    }

    /**
     * The timeline of the supplier as of $today: back as far as the page shows by default, ahead as far as a reminder
     * can reach.
     *
     * @return list<array<string,mixed>>
     */
    private function items(int $supplierId, \DateTimeImmutable $today): array
    {
        $to = $today->modify('+' . self::MAX_LEAD_DAYS . ' days')->format('Y-m-d');
        return $this->timeline->build($supplierId, $today, $this->from($today), $to)['items'];
    }

    private function from(\DateTimeImmutable $today): string
    {
        return ObligationTimelineService::defaultRange($today)[0];
    }

    /** @return array<int, string> */
    private function supplierNames(): array
    {
        return array_map('strval', $this->db->pdo()->query(
            "SELECT id, COALESCE(NULLIF(display_name, ''), company_name) FROM supplier"
        )->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
