<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Repository\EnvelopeNoticeRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Service\Bank\StatementMatcher;
use MyInvoice\Service\Invoice\InvoicePaymentService;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Tax\Envelope\EnvelopeNoticeService;
use MyInvoice\Tests\Support\FilingFixture;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * The "how much to set aside" e-mail against the database: the split of a real payment, the income of the year and its
 * threshold, once per payment, opt-in, retry after a failed send, the wiring into the bank matcher and the rendered
 * template. Nothing is really sent — the mailer is a mock or a real one with a capturing transport. Year 2099 keeps the
 * income of the year free of the database's own invoices.
 */
#[Group('integration')]
final class EnvelopeNoticeTest extends TestCase
{
    private const RECIPIENT = 'envelope@example.invalid';

    private ?FilingFixture $fx = null;
    private EnvelopeNoticeRepository $repo;
    private InvoicePaymentService $payments;
    /** @var array<string,mixed>|null */
    private ?array $storedSettings = null;
    /** @var list<array{code:string, to:list<string>, vars:array<string,mixed>}> */
    private array $mails = [];

    protected function setUp(): void
    {
        $this->fx = FilingFixture::boot($this);
        $this->repo = $this->fx->container->get(EnvelopeNoticeRepository::class);
        if (!$this->repo->isAvailable()) {
            self::markTestSkipped('Migrace 9018 (envelope notice) není aplikovaná.');
        }
        $this->payments = $this->fx->container->get(InvoicePaymentService::class);
        $stmt = $this->fx->pdo->prepare('SELECT * FROM envelope_notice_settings WHERE supplier_id = ?');
        $stmt->execute([$this->fx->supplierId]);
        $this->storedSettings = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $this->fx->payer();
        $this->settings(['enabled' => true, 'recipient' => self::RECIPIENT]);
    }

    protected function tearDown(): void
    {
        if ($this->fx === null || !isset($this->payments)) {
            return;
        }
        $this->fx->pdo->prepare('DELETE FROM invoice_payments WHERE invoice_id IN (SELECT id FROM invoices WHERE varsymbol LIKE ?)')
            ->execute(['ENV99%']);
        $this->fx->pdo->prepare('DELETE FROM envelope_notice_settings WHERE supplier_id = ?')->execute([$this->fx->supplierId]);
        if ($this->storedSettings !== null) {
            $row = $this->storedSettings;
            unset($row['updated_at']);
            $cols = implode(', ', array_keys($row));
            $this->fx->pdo->prepare("INSERT INTO envelope_notice_settings ($cols) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')')
                ->execute(array_values($row));
        }
        $this->fx->restore();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @param array<string,mixed> $changes */
    private function settings(array $changes): void
    {
        $this->repo->saveSettings($this->fx->supplierId, array_replace(EnvelopeNoticeRepository::DEFAULT_SETTINGS, $changes));
    }

    private function invoice(string $varsymbol, float $base, float $vat, string $taxDate = '2099-01-31'): int
    {
        $client = $this->fx->client('Obálkový klient s.r.o.');
        return $this->fx->sale($varsymbol, $client, $taxDate, $base, $vat, $vat > 0 ? 21.0 : 0.0, $vat > 0 ? '1' : null);
    }

    private function pay(int $invoiceId, float $amount, string $paidOn = '2099-02-20'): int
    {
        return $this->payments->recordPayment($invoiceId, $amount, $paidOn, ['source' => 'bank'])['payment_id'];
    }

    private function service(?Mailer $mailer = null): EnvelopeNoticeService
    {
        if ($mailer === null) {
            $mailer = $this->createStub(Mailer::class);
            $mailer->method('sendTemplate')->willReturnCallback(function (string $code, string $locale, array $to, array $vars): string {
                $this->mails[] = ['code' => $code, 'to' => $to, 'vars' => $vars];
                return '250 OK';
            });
        }
        return new EnvelopeNoticeService(
            $this->repo,
            $this->fx->container->get(TaxProfileRepository::class),
            $mailer,
            $this->fx->container->get(Config::class),
            new NullLogger(),
        );
    }

    // ── tests ───────────────────────────────────────────────────────────────

    public function testAPaymentWithVatIsAnnouncedOnceWithTheVatAndTheTaxShare(): void
    {
        $paymentId = $this->pay($this->invoice('ENV99001', 120000.0, 25200.0), 145200.0);
        $service = $this->service();

        self::assertSame(['status' => 'sent', 'to' => self::RECIPIENT], $service->notifyPayment($paymentId));
        self::assertSame(['status' => 'skipped', 'reason' => 'already_sent'], $service->notifyPayment($paymentId));

        self::assertCount(1, $this->mails);
        [$mail] = $this->mails;
        self::assertSame('envelope_notice', $mail['code']);
        self::assertSame([self::RECIPIENT], $mail['to'], 'the client never gets it');
        self::assertSame('25 200 Kč', $mail['vars']['vat']);
        self::assertSame('18 000 Kč', $mail['vars']['tax']);
        self::assertSame('102 000 Kč', $mail['vars']['rest']);
        self::assertSame(['15 % z 120 000 Kč'], $mail['vars']['tax_parts']);
        self::assertSame('0 Kč', $mail['vars']['income_before'], 'the paid invoice is not counted twice');
        self::assertSame('Z platby 145 200 Kč odlož: DPH 25 200 Kč, daně 18 000 Kč (faktura ENV99001)', $mail['vars']['subject']);
        self::assertNotNull($this->repo->payment($paymentId)['envelope_notice_sent_at']);
    }

    public function testThePartAboveTheIncomeThresholdUsesTheHighRate(): void
    {
        $this->settings(['enabled' => true, 'recipient' => self::RECIPIENT, 'income_threshold' => 150000.0]);
        $this->pay($this->invoice('ENV99002', 100000.0, 0.0), 100000.0, '2099-02-10');
        $paymentId = $this->pay($this->invoice('ENV99003', 100000.0, 0.0), 100000.0, '2099-03-10');

        $this->service()->notifyPayment($paymentId);

        $vars = $this->mails[0]['vars'];
        self::assertSame('0 Kč', $vars['vat']);
        self::assertFalse($vars['has_vat']);
        self::assertSame(['15 % z 50 000 Kč', '38 % z 50 000 Kč'], $vars['tax_parts']);
        self::assertSame('26 500 Kč', $vars['tax']);
        self::assertSame('100 000 Kč', $vars['income_before']);
        self::assertTrue($vars['over_threshold']);
    }

    public function testAPartialPaymentCarriesItsShareAndCountsOnTopOfTheIncome(): void
    {
        $invoiceId = $this->invoice('ENV99004', 100000.0, 21000.0);
        $paymentId = $this->pay($invoiceId, 12100.0);

        $this->service()->notifyPayment($paymentId);

        $vars = $this->mails[0]['vars'];
        self::assertSame('2 100 Kč', $vars['vat']);
        self::assertSame('1 500 Kč', $vars['tax']);
        self::assertSame('10 000 Kč', $vars['income_after']);
    }

    public function testNothingIsSentWhenSwitchedOffOrWithoutRecipient(): void
    {
        $paymentId = $this->pay($this->invoice('ENV99005', 1000.0, 210.0), 1210.0);

        $this->settings(['enabled' => false, 'recipient' => self::RECIPIENT]);
        self::assertSame('disabled', $this->service()->notifyPayment($paymentId)['reason']);
        $this->settings(['enabled' => true, 'recipient' => '']);
        self::assertSame('no_recipient', $this->service()->notifyPayment($paymentId)['reason']);

        self::assertSame([], $this->mails);
        self::assertNull($this->repo->payment($paymentId)['envelope_notice_sent_at']);
    }

    public function testAFailedSendIsRetriedByTheNextCall(): void
    {
        $paymentId = $this->pay($this->invoice('ENV99006', 1000.0, 210.0), 1210.0);
        $failing = $this->createStub(Mailer::class);
        $failing->method('sendTemplate')->willThrowException(new \RuntimeException('SMTP down'));

        self::assertSame(['status' => 'failed', 'reason' => 'SMTP down'], $this->service($failing)->notifyPayment($paymentId));
        self::assertNull($this->repo->payment($paymentId)['envelope_notice_sent_at']);
        self::assertSame('sent', $this->service()->notifyPayment($paymentId)['status']);
    }

    public function testTheBankMatcherAndTheActionsGetTheService(): void
    {
        $matcher = $this->fx->container->get(StatementMatcher::class);
        self::assertInstanceOf(EnvelopeNoticeService::class, (new \ReflectionProperty($matcher, 'envelopeNotice'))->getValue($matcher));
        foreach ([\MyInvoice\Action\Invoice\MarkPaidAction::class, \MyInvoice\Action\Invoice\CreatePaymentAction::class, \MyInvoice\Action\Bank\BankStatementAction::class] as $action) {
            $instance = $this->fx->container->get($action);
            self::assertInstanceOf(EnvelopeNoticeService::class, (new \ReflectionProperty($instance, 'envelopeNotice'))->getValue($instance), $action);
        }
    }

    public function testTheTemplateRendersTheAmountsAndTheTestMark(): void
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
        $mailer = new Mailer(
            $this->fx->container->get(Config::class),
            new NullLogger(),
            $this->fx->db,
            $this->fx->container->get(EmailTemplateRepository::class),
        );
        (new \ReflectionProperty(Mailer::class, 'transport'))->setValue($mailer, $transport);
        $paymentId = $this->pay($this->invoice('ENV99007', 120000.0, 25200.0), 145200.0);

        $this->service($mailer)->notifyPayment($paymentId);
        $sent = $this->service($mailer)->sendTest($this->fx->supplierId, $paymentId);

        [$real, $test] = $transport->sent;
        self::assertSame(self::RECIPIENT, $real->getTo()[0]->getAddress());
        self::assertStringContainsString('Obálka DPH', $real->getHtmlBody());
        self::assertStringContainsString('25 200 Kč', $real->getHtmlBody());
        self::assertStringContainsString('Obálkový klient s.r.o.', $real->getTextBody());
        self::assertStringContainsString('Daně:  18 000 Kč (15 % z 120 000 Kč)', $real->getTextBody());
        self::assertStringNotContainsString('Zkušební', $real->getTextBody());
        self::assertSame('[Zkouška] ' . $real->getSubject(), $test->getSubject());
        self::assertSame($test->getSubject(), $sent['subject']);
        self::assertStringContainsString('Zkušební e-mail', $test->getTextBody());
    }
}
