<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Action\Timeline\TimelineReminderAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\RoleMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Repository\ObligationTimelineRepository;
use MyInvoice\Repository\TimelineReminderRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use MyInvoice\Service\Timeline\ObligationTimelineService;
use MyInvoice\Service\Timeline\Reminder\ReminderDigest;
use MyInvoice\Service\Timeline\Reminder\TimelineReminderService;
use MyInvoice\Tests\Support\FilingFixture;
use MyInvoice\Tests\Support\TimelinePaymentsState;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * E-mail reminders of the timeline against the database: who gets what and when, the stage log, the weekly overview,
 * the dry run, the settings endpoints and the rendered template. Nothing is ever really sent — the mailer is a mock or a
 * real one with a capturing transport.
 *
 * The subscriptions of the database are set aside for the test, so only the synthetic users created here are served;
 * their log rows go away with them. 2099-03-02 is a Monday.
 */
#[Group('integration')]
final class TimelineReminderTest extends TestCase
{
    private const MONDAY = '2099-03-02';

    private ?FilingFixture $fx = null;
    private ?TimelinePaymentsState $payments = null;
    private TimelineReminderRepository $repo;
    private ObligationTimelineRepository $timelineRepo;
    /** @var list<array<string,mixed>> */
    private array $storedSettings = [];
    /** @var list<int> */
    private array $userIds = [];
    /** @var list<int> */
    private array $customIds = [];
    /** @var list<array{code:string, locale:string, to:list<string>, vars:array<string,mixed>}> */
    private array $mails = [];

    protected function setUp(): void
    {
        $this->fx = FilingFixture::boot($this);
        $this->repo = $this->fx->container->get(TimelineReminderRepository::class);
        $this->timelineRepo = $this->fx->container->get(ObligationTimelineRepository::class);
        if (!$this->repo->isAvailable() || !$this->timelineRepo->hasPaymentTables()) {
            self::markTestSkipped('Migrace 9016 (timeline reminders) není aplikovaná.');
        }
        $this->storedSettings = $this->fx->pdo->query('SELECT * FROM timeline_reminder_settings')->fetchAll(PDO::FETCH_ASSOC);
        $this->fx->pdo->exec('DELETE FROM timeline_reminder_settings');
        $this->payments = new TimelinePaymentsState($this->fx->pdo, $this->fx->supplierId);
        $this->payments->stash();
        $this->fx->configureSupplier(['taxpayer_type' => null, 'flat_tax_band' => 'none']);
        $this->fx->vatHistory([['2000-01-01', 'non_payer']]);
    }

    protected function tearDown(): void
    {
        if ($this->fx === null || !isset($this->payments)) {
            return;
        }
        foreach ($this->customIds as $id) {
            $this->timelineRepo->deleteCustom($this->fx->supplierId, $id);
        }
        foreach ($this->userIds as $id) {
            $this->fx->pdo->prepare('DELETE FROM activity_log WHERE user_id = ?')->execute([$id]);
            $this->fx->pdo->prepare('DELETE FROM user_suppliers WHERE user_id = ?')->execute([$id]);
            $this->fx->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        }
        $this->fx->pdo->exec('DELETE FROM timeline_reminder_settings');
        foreach ($this->storedSettings as $row) {
            $this->fx->pdo->prepare(
                'INSERT INTO timeline_reminder_settings (user_id, enabled, lead_days, weekly_overview, updated_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([$row['user_id'], $row['enabled'], $row['lead_days'], $row['weekly_overview'], $row['updated_at']]);
        }
        $this->payments->restore();
        $this->fx->restore();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function user(string $role, ?bool $enabled = true, bool $weekly = true, string $locale = 'cs', int $lead = 7, bool $active = true): int
    {
        $this->fx->pdo->prepare('INSERT INTO users (email, password_hash, name, role, locale, is_active) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['reminder-' . bin2hex(random_bytes(6)) . '@example.invalid', str_repeat('x', 60), 'Jana Testovací', $role, $locale, (int) $active]);
        $id = (int) $this->fx->pdo->lastInsertId();
        $this->userIds[] = $id;
        if ($enabled !== null) {
            $this->repo->saveSettings($id, $enabled, $lead, $weekly);
        }
        return $id;
    }

    private function custom(string $title, string $due, ?string $doneAt = null): int
    {
        $id = $this->timelineRepo->createCustom($this->fx->supplierId, [
            'title' => $title, 'due_date' => $due, 'start_date' => null, 'category' => 'custom',
            'note' => "Poznámka k $title & <spol>", 'url' => null, 'done_at' => $doneAt, 'done_by' => null,
        ], null);
        $this->customIds[] = $id;
        return $id;
    }

    private function service(?Mailer $mailer = null): TimelineReminderService
    {
        $c = $this->fx->container;
        if ($mailer === null) {
            $mailer = $this->createStub(Mailer::class);
            $mailer->method('sendTemplate')->willReturnCallback(function (string $code, string $locale, array $to, array $vars): string {
                $this->mails[] = compact('code', 'locale', 'to', 'vars');
                return '250 OK';
            });
        }
        return new TimelineReminderService(
            $this->fx->db,
            $c->get(ObligationTimelineService::class),
            $this->repo,
            new SupplierAccessResolver($this->fx->db, $c->get(\MyInvoice\Repository\UserSupplierRepository::class)),
            $c->get(ReminderDigest::class),
            $mailer,
        );
    }

    /** @return array<string,mixed> */
    private function run_(string $date, bool $dryRun = false, ?Mailer $mailer = null): array
    {
        $this->mails = [];
        return $this->service($mailer)->run(new \DateTimeImmutable($date), $dryRun);
    }

    /**
     * What a user got about the custom items of the test supplier: "<stage or weekly> <title>".
     *
     * @return list<string>
     */
    private function announced(array $report, int $userId): array
    {
        $out = [];
        foreach ($report['digests'] as $digest) {
            if ($digest['user_id'] !== $userId || $digest['supplier_id'] !== $this->fx->supplierId) {
                continue;
            }
            foreach ($digest['sections'] as $section) {
                foreach ($section['items'] as $item) {
                    if (str_starts_with($item['key'], 'custom:')) {
                        $out[] = ($item['stage'] ?? 'weekly') . ' ' . $item['title'];
                    }
                }
            }
        }
        sort($out);
        return $out;
    }

    private function logRows(int $userId): int
    {
        $stmt = $this->fx->pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM timeline_reminder_log WHERE user_id = ?) + (SELECT COUNT(*) FROM timeline_reminder_digests WHERE user_id = ?)'
        );
        $stmt->execute([$userId, $userId]);
        return (int) $stmt->fetchColumn();
    }

    // ── the daily run ───────────────────────────────────────────────────────

    public function testStagesAreSentOnceAndAMissedDayIsCaughtUp(): void
    {
        $user = $this->user('admin', weekly: false);
        $this->custom('po', '2099-02-27');
        $this->custom('dnes', '2099-03-02');
        $this->custom('zitra', '2099-03-03');
        $this->custom('za7', '2099-03-09');
        $this->custom('za9', '2099-03-11');
        $this->custom('hotovo', '2099-03-04', '2099-03-01 10:00:00');
        $postponed = $this->custom('za14', '2099-03-16');

        $first = $this->run_(self::MONDAY);
        self::assertSame(['overdue po', 'today dnes', 'tomorrow zitra', 'window za7'], $this->announced($first, $user));
        self::assertSame(0, $first['errors'], json_encode($first['details']));
        self::assertSame(count($first['digests']), count($this->mails), 'one e-mail per digest');
        self::assertSame($first['sent'], count($this->mails));

        $again = $this->run_(self::MONDAY);
        self::assertSame([], $this->mails, 'a second run the same day sends nothing');
        self::assertGreaterThanOrEqual(1, $again['already_sent']);

        self::assertSame(['overdue dnes', 'today zitra'], $this->announced($this->run_('2099-03-03'), $user));

        // Three days without a run: the window of "za9" and the overdue of "zitra" arrive late, not never.
        self::assertSame(['overdue zitra', 'window za9'], $this->announced($this->run_('2099-03-06'), $user));

        self::assertSame(['overdue za7', 'tomorrow za9', 'window za14'], $this->announced($this->run_('2099-03-10'), $user));

        // Postponed: a new due date is announced again.
        $item = $this->timelineRepo->findCustom($this->fx->supplierId, $postponed);
        $this->timelineRepo->updateCustom($this->fx->supplierId, $postponed, ['due_date' => '2099-03-18', 'done_by' => null] + $item);
        self::assertSame(['today za9', 'window za14'], $this->announced($this->run_('2099-03-11'), $user));
    }

    public function testAFailedSendIsNotRecordedAndIsRetried(): void
    {
        $user = $this->user('admin', weekly: false);
        $this->custom('zitra', '2099-03-04');
        $failing = $this->createStub(Mailer::class);
        $failing->method('sendTemplate')->willThrowException(new \RuntimeException('SMTP down'));

        $report = $this->run_('2099-03-03', mailer: $failing);
        self::assertGreaterThanOrEqual(1, $report['errors']);
        self::assertSame(0, $report['sent']);
        self::assertSame(0, $this->logRows($user));

        self::assertSame(['tomorrow zitra'], $this->announced($this->run_('2099-03-03'), $user));
    }

    public function testMondayAddsTheOverviewOfThisAndTheNextWeek(): void
    {
        $with = $this->user('admin', lead: 1);
        $without = $this->user('admin', weekly: false, lead: 1);
        $this->custom('za9', '2099-03-11');
        $this->custom('za13', '2099-03-15');
        $this->custom('za14', '2099-03-16');

        $monday = $this->run_(self::MONDAY);
        self::assertSame(['weekly za13', 'weekly za9'], $this->announced($monday, $with), 'nothing else is due: the overview alone');
        self::assertSame([], $this->announced($monday, $without));
        $this->run_(self::MONDAY);
        self::assertSame([], $this->mails, 'an e-mail made of the overview alone counts as the digest of the day');

        // The overview only goes out on Mondays.
        self::assertSame([], $this->announced($this->run_('2099-03-05'), $with));
    }

    public function testOnMondayAnItemIsListedOnlyOnce(): void
    {
        $user = $this->user('admin', lead: 7);
        $this->custom('po', '2099-02-27');
        $this->custom('dnes', '2099-03-02');
        $this->custom('zitra', '2099-03-03');
        $this->custom('za7', '2099-03-09');
        $this->custom('za9', '2099-03-11');

        // Each item once, in its stage; the overview keeps only what is not announced above.
        self::assertSame(
            ['overdue po', 'today dnes', 'tomorrow zitra', 'weekly za9', 'window za7'],
            $this->announced($this->run_(self::MONDAY, dryRun: true), $user),
        );
    }

    public function testStandingOrderCoveredPaymentsAreNotReminded(): void
    {
        $user = $this->user('admin', weekly: false);
        $this->fx->configureSupplier(['taxpayer_type' => 'fo', 'flat_tax_band' => 'band1']);
        $keys = function (array $report) use ($user): array {
            $out = [];
            foreach ($report['digests'] as $d) {
                if ($d['user_id'] === $user && $d['supplier_id'] === $this->fx->supplierId) {
                    foreach ($d['sections'] as $s) {
                        array_push($out, ...array_column($s['items'], 'key'));
                    }
                }
            }
            return $out;
        };
        self::assertContains('pausal:2099-03', $keys($this->run_('2099-03-13', true)));

        $this->timelineRepo->createStandingOrder($this->fx->supplierId, [
            'type' => 'pausal', 'amount' => 9984.0, 'day_of_month' => 15, 'pays_for' => 'current', 'valid_from' => '2099-01-01', 'valid_to' => null, 'note' => null,
        ], null);
        self::assertNotContains('pausal:2099-03', $keys($this->run_('2099-03-13', true)), 'still to be paid by the order');
        self::assertNotContains('pausal:2099-03', $keys($this->run_('2099-03-19', true)), 'paid by the order');
    }

    public function testOnlyActiveSubscribersWithAccessToTheTimelineAreServed(): void
    {
        $other = (int) $this->fx->pdo->query("SELECT id FROM supplier WHERE id <> {$this->fx->supplierId} ORDER BY id LIMIT 1")->fetchColumn();
        $this->custom('zitra', '2099-03-04');

        $admin = $this->user('admin', weekly: false);
        $accountant = $this->user('accountant', weekly: false);
        $silent = $this->user('accountant', null);
        $off = $this->user('admin', false);
        $inactive = $this->user('admin', active: false);
        $readonly = $this->user('readonly');
        $elsewhere = $this->user('accountant', weekly: false);
        $readonlyHere = $this->user('accountant', weekly: false);
        if ($other > 0) {
            $this->fx->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role) VALUES (?, ?, NULL)')->execute([$elsewhere, $other]);
        }
        $this->fx->pdo->prepare("INSERT INTO user_suppliers (user_id, supplier_id, role) VALUES (?, ?, 'readonly')")->execute([$readonlyHere, $this->fx->supplierId]);

        $report = $this->run_('2099-03-03');
        self::assertSame(['tomorrow zitra'], $this->announced($report, $admin));
        self::assertSame(['tomorrow zitra'], $this->announced($report, $accountant));
        foreach (compact('silent', 'off', 'inactive', 'readonly', 'readonlyHere') as $name => $id) {
            self::assertSame([], $this->announced($report, $id), $name);
            self::assertNotContains($id, array_column($report['digests'], 'user_id'), $name);
        }
        self::assertSame([], $this->announced($report, $elsewhere));
        if ($other > 0) {
            foreach ($report['digests'] as $digest) {
                if ($digest['user_id'] === $elsewhere) {
                    self::assertSame($other, $digest['supplier_id']);
                }
            }
        }
    }

    public function testTheDryRunNeitherSendsNorRecords(): void
    {
        $user = $this->user('admin');
        $this->custom('zitra', '2099-03-04');
        $never = $this->createMock(Mailer::class);
        $never->expects(self::never())->method('sendTemplate');

        $report = $this->run_('2099-03-03', true, $never);

        self::assertSame(['tomorrow zitra'], $this->announced($report, $user));
        self::assertSame(0, $report['sent']);
        self::assertSame(0, $this->logRows($user));
    }

    public function testTheCommandLinePreview(): void
    {
        $user = $this->user('admin', weekly: false);
        $this->custom('Úkol pro náhled', '2099-03-04');
        $runs = fn (): int => (int) $this->fx->pdo->query("SELECT COUNT(*) FROM cron_runs WHERE script = 'cron-timeline-reminders'")->fetchColumn();
        $before = $runs();
        $cli = static function (string $args): array {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/bin/cron-timeline-reminders.php') . " $args 2>&1", $lines, $code);
            return [implode("\n", $lines), $code];
        };

        [$output, $code] = $cli('--dry-run --date=2099-03-03');
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('DRY RUN for 2099-03-03', $output);
        self::assertStringContainsString('2099-03-04  tomorrow  Úkol pro náhled', $output);
        self::assertSame(0, $this->logRows($user));
        self::assertSame($before, $runs(), 'a preview leaves no heartbeat');

        [$output, $code] = $cli('--date=2099-03-03');
        self::assertSame(2, $code, 'another date only previews');
        self::assertStringContainsString('--dry-run', $output);
        self::assertSame(2, $cli('--dry-run --date=2099-02-30')[1]);
        self::assertSame(2, $cli('--force')[1]);
    }

    public function testTheMigrationSubscribesTheAdminsOnlyAndKeepsAChoice(): void
    {
        $admin = $this->user('admin', null);
        $optedOut = $this->user('admin', false);
        $accountant = $this->user('accountant', null);
        $sql = (string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/9016_timeline_reminders.sql');
        self::assertSame(1, preg_match('/^INSERT IGNORE INTO timeline_reminder_settings.*?;$/ms', $sql, $seed));

        $this->fx->pdo->exec($seed[0]);

        self::assertSame(['enabled' => true, 'lead_days' => 7, 'weekly_overview' => true], $this->repo->settings($admin));
        self::assertFalse($this->repo->settings($optedOut)['enabled']);
        self::assertFalse($this->repo->settings($accountant)['enabled']);
    }

    // ── settings endpoints ──────────────────────────────────────────────────

    private function action(?Mailer $mailer = null): TimelineReminderAction
    {
        $c = $this->fx->container;
        return new TimelineReminderAction($this->repo, $this->service($mailer), $c->get(ActivityLogger::class), $c->get(IpMatcher::class), new NullLogger());
    }

    private function request(string $method, int $userId, string $role, ?array $body = null): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/timeline/reminders')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->fx->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId, 'role' => $role]);
        return $body === null ? $request : $request->withParsedBody($body);
    }

    /** @return array<string,mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testEveryoneChangesOnlyTheirOwnSettings(): void
    {
        $admin = $this->user('admin', null);
        $accountant = $this->user('accountant', null);

        $mine = $this->json($this->action()->get($this->request('GET', $accountant, 'accountant'), new Response()));
        self::assertSame([false, 7, true, true], [$mine['enabled'], $mine['lead_days'], $mine['weekly_overview'], $mine['available']]);
        self::assertStringEndsWith('@example.invalid', $mine['email']);

        // A user id in the body is ignored: the admin cannot subscribe the accountant.
        $saved = $this->action()->save($this->request('PUT', $admin, 'admin', ['user_id' => $accountant, 'enabled' => true, 'lead_days' => 14]), new Response());
        self::assertSame(200, $saved->getStatusCode());
        self::assertSame(['enabled' => true, 'lead_days' => 14, 'weekly_overview' => true], $this->repo->settings($admin));
        self::assertFalse($this->repo->settings($accountant)['enabled']);

        // A partial change keeps the rest; the accountant switches herself on.
        $this->action()->save($this->request('PUT', $admin, 'admin', ['weekly_overview' => false]), new Response());
        self::assertSame(['enabled' => true, 'lead_days' => 14, 'weekly_overview' => false], $this->repo->settings($admin));
        $this->action()->save($this->request('PUT', $accountant, 'accountant', ['enabled' => true]), new Response());
        self::assertTrue($this->repo->settings($accountant)['enabled']);

        foreach ([0, 31, 'týden', null, 2.5] as $lead) {
            $bad = $this->action()->save($this->request('PUT', $admin, 'admin', ['lead_days' => $lead]), new Response());
            self::assertSame(422, $bad->getStatusCode(), var_export($lead, true));
        }
        self::assertSame(14, $this->repo->settings($admin)['lead_days']);
    }

    public function testReadonlyUsersHaveNoReminders(): void
    {
        $readonly = $this->user('readonly', null);
        foreach (['get' => 'GET', 'save' => 'PUT', 'test' => 'POST'] as $method => $verb) {
            $response = $this->action()->$method($this->request($verb, $readonly, 'readonly', ['enabled' => true]), new Response());
            self::assertSame(403, $response->getStatusCode(), $method);
        }
        self::assertFalse($this->repo->settings($readonly)['enabled']);

        // The role layer refuses the paths before the action as well.
        $middleware = $this->fx->container->get(RoleMiddleware::class);
        $handler = new class implements \Psr\Http\Server\RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                return new Response();
            }
        };
        foreach (['GET /api/timeline/reminders', 'PUT /api/timeline/reminders', 'POST /api/timeline/reminders/test'] as $route) {
            [$verb, $path] = explode(' ', $route);
            $request = (new ServerRequestFactory())->createServerRequest($verb, $path)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $readonly, 'role' => 'readonly']);
            self::assertSame(403, $middleware->process($request, $handler)->getStatusCode(), $route);
        }
    }

    public function testTheTestButtonSendsTodaysDigestAndRecordsNothing(): void
    {
        $user = $this->user('admin', false, weekly: false);
        $this->custom('dnes', date('Y-m-d'));

        $first = $this->action()->test($this->request('POST', $user, 'admin'), new Response());
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        self::assertCount(1, $this->mails, 'sent even while the reminders are off');
        self::assertSame('timeline_reminder', $this->mails[0]['code']);
        self::assertStringEndsWith('@example.invalid', $this->mails[0]['to'][0]);
        self::assertStringStartsWith('[Zkouška] Harmonogram: ', $this->mails[0]['vars']['subject']);
        self::assertContains('dnes', array_column(array_merge(...array_column($this->mails[0]['vars']['sections'], 'items')), 'title'));
        self::assertSame(0, $this->logRows($user));

        // The stage log does not hide anything from the test e-mail.
        $this->repo->saveSettings($user, true, 7, false);
        $this->run_(date('Y-m-d'));
        $logged = $this->logRows($user);
        $this->mails = [];
        $this->action()->test($this->request('POST', $user, 'admin'), new Response());
        self::assertContains('dnes', array_column(array_merge(...array_column($this->mails[0]['vars']['sections'], 'items')), 'title'));
        self::assertSame($logged, $this->logRows($user));

        $failing = $this->createStub(Mailer::class);
        $failing->method('sendTemplate')->willThrowException(new \RuntimeException('SMTP down'));
        $failed = $this->action($failing)->test($this->request('POST', $user, 'admin'), new Response());
        self::assertSame(502, $failed->getStatusCode());
        self::assertSame('mail_failed', $this->json($failed)['error']['code']);
    }

    // ── the e-mail itself ───────────────────────────────────────────────────

    /** The real mailer and templates, with a transport that only collects the messages. */
    private function capturingMailer(TransportInterface $transport): Mailer
    {
        $mailer = new Mailer(
            $this->fx->container->get(Config::class),
            new NullLogger(),
            $this->fx->db,
            $this->fx->container->get(EmailTemplateRepository::class),
        );
        (new \ReflectionProperty(Mailer::class, 'transport'))->setValue($mailer, $transport);
        return $mailer;
    }

    public function testTheTemplatesRenderInBothLanguagesAlsoAsAnEditedCopy(): void
    {
        $transport = new class implements TransportInterface {
            /** @var list<Email> */
            public array $sent = [];

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->sent[] = $message;
                return null;
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };
        $mailer = $this->capturingMailer($transport);
        $cs = $this->user('admin', weekly: false);
        $en = $this->user('admin', weekly: false, locale: 'en');
        $this->custom('Zaplatit "nájem" & služby', '2099-03-04');
        $send = fn (int $user): array => $this->service($mailer)->sendTest($user, $this->fx->supplierId, new \DateTimeImmutable('2099-03-03'));

        $send($cs);
        $send($en);
        [$czech, $english] = $transport->sent;
        self::assertStringStartsWith('[Zkouška] Harmonogram: ', $czech->getSubject());
        self::assertStringContainsString('Blíží se', $czech->getHtmlBody());
        self::assertStringContainsString('Zaplatit &quot;nájem&quot; &amp; služby', $czech->getHtmlBody());
        self::assertStringContainsString('&lt;spol&gt;', $czech->getHtmlBody(), 'a note is never markup');
        self::assertStringContainsString('středa 04. 03. 2099', $czech->getHtmlBody());
        self::assertStringContainsString('/timeline?item=custom%3A', $czech->getHtmlBody());
        self::assertStringContainsString('Zaplatit "nájem" & služby', $czech->getTextBody(), 'plain text is not HTML-escaped');
        self::assertStringContainsString('Co udělat: Poznámka k', $czech->getTextBody());
        self::assertStringContainsString("&supplier={$this->fx->supplierId}", $czech->getTextBody());
        self::assertStringStartsWith('[Test] Timeline: ', $english->getSubject());
        self::assertStringContainsString('Coming up', $english->getHtmlBody());
        self::assertStringContainsString('Wednesday 03/04/2099', $english->getTextBody());

        // The copy an admin saves in "E-mail templates" renders in the sandbox and gets the composed subject.
        $templates = $this->fx->container->get(EmailTemplateRepository::class);
        if ($templates->find('timeline_reminder', 'cs') !== null) {
            self::markTestSkipped('The database has its own timeline_reminder template.');
        }
        $dir = dirname(__DIR__, 3) . '/templates/email';
        $html = (string) file_get_contents("$dir/timeline_reminder.cs.html.twig");
        $text = (string) file_get_contents("$dir/timeline_reminder.cs.txt.twig");
        self::assertNull($mailer->validateUserTemplate($html, $text));
        $templates->save('timeline_reminder', 'cs', '{{ summary|raw }}', $html, $text, null);
        try {
            $send($cs);
        } finally {
            $templates->delete('timeline_reminder', 'cs');
        }
        self::assertSame($czech->getSubject(), $transport->sent[2]->getSubject());
        self::assertSame($czech->getHtmlBody(), $transport->sent[2]->getHtmlBody());
    }
}
