<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Timeline;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Timeline\Reminder\ReminderDigest;
use MyInvoice\Service\Timeline\Reminder\ReminderStages;
use MyInvoice\Service\Timeline\Reminder\TimelineTexts;
use MyInvoice\Service\Timeline\TimelineItem;
use PHPUnit\Framework\TestCase;

/**
 * The wording of a reminder: titles and "what to do" come from the web catalogue with the parameters formatted like on
 * the page, and the subject counts what waits.
 */
final class ReminderDigestTest extends TestCase
{
    private ReminderDigest $digest;
    private TimelineTexts $texts;

    protected function setUp(): void
    {
        $this->texts = new TimelineTexts();
        $this->digest = new ReminderDigest($this->texts, new Config(['app' => ['url' => 'https://faktury.example.test/']]));
    }

    /** @return array<string,mixed> */
    private static function item(string $key, string $type, string $due, array $options = []): array
    {
        return TimelineItem::make($key, $type, 'pausal', $due, $options);
    }

    /** @return array<string,mixed> */
    private static function pausal(string $key = 'pausal:2099-12', string $due = '2099-12-21'): array
    {
        return self::item($key, 'pausal', $due, [
            'params' => ['year' => 2099, 'month' => 12, 'band' => 'band1'], 'amount' => 9162.0, 'legal' => '§ 7a ZDP',
        ]);
    }

    public function testTextsMatchThePageWording(): void
    {
        $pausal = self::pausal();
        self::assertSame('Záloha na paušální daň za prosinec 2099', $this->texts->title($pausal, 'cs'));
        self::assertSame(
            'Zaplaťte měsíční zálohu pro pásmo 1 na účet finančního úřadu do 20. dne v měsíci. Aplikace platbu nesleduje – po zaplacení položku odškrtněte.',
            $this->texts->what($pausal, 'cs'),
        );
        self::assertSame('Flat-tax advance for December 2099', $this->texts->title($pausal, 'en'));

        $dph = self::item('dph:2099-Q1', 'dph', '2099-04-27', ['params' => ['period' => 'quarterly', 'year' => 2099, 'month' => null, 'quarter' => 1]]);
        self::assertSame('Přiznání k DPH za 1. čtvrtletí 2099', $this->texts->title($dph, 'cs'));

        $monthly = self::item('vat_payment:2099-01', 'vat_payment', '2099-02-25', ['params' => ['period' => 'monthly', 'year' => 2099, 'month' => 1, 'quarter' => null]]);
        self::assertSame('Zaplatit DPH za leden 2099', $this->texts->title($monthly, 'cs'));

        $return = self::item('income_tax:2098', 'income_tax', '2099-05-04', [
            'params' => ['year' => 2098, 'form' => 'dpfdp7', 'paper_due_date' => '2099-04-01', 'advisor_due_date' => '2099-07-01'],
        ]);
        self::assertSame('Přiznání k dani z příjmů (DPFO) za 2098', $this->texts->title($return, 'cs'));
        self::assertStringContainsString('do 04. 05. 2099, papírově do 01. 04. 2099', $this->texts->what($return, 'cs'));

        $advance = self::item('tax_advance:2099-06', 'income_tax_advance', '2099-06-15', [
            'params' => ['base_year' => 2098, 'share' => 40, 'frequency' => 'semiannual', 'tax' => 123456.0],
        ]);
        self::assertStringContainsString("za 2098 (123\u{00a0}456\u{00a0}Kč) se platí dvakrát ročně", $this->texts->what($advance, 'cs'));

        $docs = self::item('deduction_docs:2098', 'deduction_documents', '2099-02-15', ['params' => ['year' => 2098, 'claims' => ['mortgage', 'donations']]]);
        self::assertStringContainsString('úroky z hypotéky, dary', $this->texts->what($docs, 'cs'));

        $invoicing = self::item('invoicing:2099-11', 'invoicing', '2099-12-07', ['params' => ['period' => '2099-11', 'count' => 0, 'rule' => 'working_day_n', 'working_day' => 5]]);
        self::assertSame('Vystavit faktury za listopad 2099', $this->texts->title($invoicing, 'cs'));
        self::assertStringContainsString('do 5. pracovního dne', $this->texts->what($invoicing, 'cs'));

        $custom = ['custom' => ['title' => 'Oznámit klientům {DPH}', 'note' => null]] + self::item('custom:1', 'custom', '2099-01-10');
        self::assertSame('Oznámit klientům {DPH}', $this->texts->title($custom, 'cs'), 'the user\'s text is not a template');
        self::assertSame('', $this->texts->what($custom, 'cs'));
    }

    public function testSectionsItemsAndLinks(): void
    {
        $pausal = self::pausal();
        $insurance = self::item('ins_health:2099-11', 'insurance_advance_health', '2099-12-08', [
            'params' => ['period' => '2099-11', 'year' => 2099, 'month' => 11], 'amount' => 3306.0, 'amount_estimated' => true,
            'notes' => ['advance_minimum', 'non_working_day'],
        ]);
        $later = self::pausal('pausal:2100-01', '2100-01-20');
        $mail = $this->digest->compose(
            [['stage' => ReminderStages::WINDOW, 'item' => $pausal], ['stage' => ReminderStages::OVERDUE, 'item' => $insurance]],
            [$pausal, $later],
            'cs',
            3,
        );

        self::assertSame(['Po termínu', 'Blíží se', 'Tento a příští týden'], array_column($mail['sections'], 'title'));
        self::assertSame(['pausal:2100-01'], array_column($mail['sections'][2]['items'], 'key'), 'listed above, so not again in the overview');
        $overdue = $mail['sections'][0]['items'][0];
        self::assertSame('Záloha na zdravotní pojištění za listopad 2099', $overdue['title']);
        self::assertSame('úterý 08. 12. 2099', $overdue['date']);
        self::assertSame("3\u{00a0}306\u{00a0}Kč", $overdue['amount']);
        self::assertTrue($overdue['estimated']);
        self::assertStringContainsString('Termín připadá na nepracovní den', $overdue['warning']);
        self::assertSame(
            'https://faktury.example.test/timeline?item=pausal%3A2099-12&date=2099-12-21&supplier=3',
            $mail['sections'][1]['items'][0]['link'],
        );
        self::assertSame('§ 7a ZDP', $mail['sections'][1]['items'][0]['legal']);
        self::assertSame('https://faktury.example.test/timeline?supplier=3', $mail['timelineLink']);
    }

    public function testSubject(): void
    {
        $window = ['stage' => ReminderStages::WINDOW, 'item' => self::pausal()];
        $today = ['stage' => ReminderStages::TODAY, 'item' => self::pausal('pausal:2099-11', '2099-11-20')];
        $overdue = ['stage' => ReminderStages::OVERDUE, 'item' => self::pausal('pausal:2099-10', '2099-10-20')];

        self::assertSame('Harmonogram: 1 po termínu', $this->digest->compose([$overdue], [], 'cs', 1)['subject']);
        self::assertSame(
            'Harmonogram: 2 úkoly – nejbližší 20. 11. Záloha na paušální daň za prosinec 2099',
            $this->digest->compose([$window, $today], [], 'cs', 1)['subject'],
        );
        self::assertSame(
            'Harmonogram (Firma): 1 po termínu, 1 úkol – nejbližší 21. 12. Záloha na paušální daň za prosinec 2099',
            $this->digest->compose([$overdue, $window], [], 'cs', 1, 'Firma')['subject'],
        );
        // An item announced above is left out of the weekly overview, so the subject counts it once.
        $once = $this->digest->compose([$window], [self::pausal()], 'cs', 1);
        self::assertStringStartsWith('Harmonogram: 1 úkol –', $once['subject']);
        self::assertSame(['Blíží se'], array_column($once['sections'], 'title'), 'nothing left for the overview');
        $five = array_map(static fn (int $i): array => self::pausal("k:$i"), range(1, 5));
        self::assertStringStartsWith('Harmonogram: 5 úkolů –', $this->digest->compose([], $five, 'cs', 1)['subject']);
        self::assertSame(
            'Timeline: 1 overdue, 1 task – next Dec 21 Flat-tax advance for December 2099',
            $this->digest->compose([$overdue, $window], [], 'en', 1)['subject'],
        );
        self::assertSame('Harmonogram: nic nečeká', $this->digest->compose([], [], 'cs', 1)['subject']);

        $broken = ['custom' => ['title' => "Řádek\r\nBcc: x@example.invalid", 'note' => null]] + self::pausal('custom:9');
        self::assertStringNotContainsString("\n", $this->digest->compose([], [$broken], 'cs', 1)['subject']);
    }
}
