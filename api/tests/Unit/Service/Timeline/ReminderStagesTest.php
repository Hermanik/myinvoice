<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Timeline;

use MyInvoice\Repository\TimelineReminderRepository;
use MyInvoice\Service\Timeline\Reminder\ReminderStages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which items a reminder is about and in which stage — on hand-built timeline items. */
final class ReminderStagesTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function item(int $days, array $over = []): array
    {
        return $over + [
            'key' => 'dph:2099-01', 'type' => 'dph', 'due_date' => '2099-03-25', 'days_left' => $days,
            'status' => $days < 0 ? 'overdue' : ($days <= 7 ? 'due_soon' : 'upcoming'),
            'info' => false, 'params' => new \stdClass(),
        ];
    }

    /** @return array<string, array{int, int, ?string}> days left, lead days, stage */
    public static function stages(): array
    {
        return [
            'past'                          => [-1, 7, ReminderStages::OVERDUE],
            'long past but still overdue'   => [-29, 7, ReminderStages::OVERDUE],
            'today'                         => [0, 7, ReminderStages::TODAY],
            'tomorrow'                      => [1, 7, ReminderStages::TOMORROW],
            'exactly the lead'              => [7, 7, ReminderStages::WINDOW],
            'the lead day was missed'       => [3, 7, ReminderStages::WINDOW],
            'two days before'               => [2, 7, ReminderStages::WINDOW],
            'one day before the window'     => [8, 7, null],
            'longer lead'                   => [30, 30, ReminderStages::WINDOW],
            'a lead of one day: no window'  => [2, 1, null],
            'a lead of one day: tomorrow'   => [1, 1, ReminderStages::TOMORROW],
        ];
    }

    #[DataProvider('stages')]
    public function testStageByTheDaysLeft(int $days, int $lead, ?string $expected): void
    {
        self::assertSame($expected, ReminderStages::stage(self::item($days), $lead));
    }

    public function testDoneUnverifiedAndStandingOrderItemsAreSkipped(): void
    {
        foreach ([-2, 0, 1, 5] as $days) {
            self::assertNull(ReminderStages::stage(self::item($days, ['status' => 'done']), 7), "done, $days");
        }
        self::assertNull(ReminderStages::stage(self::item(-40, ['status' => 'unverified']), 7), 'not claimed to be missed');
        // A standing order still going to pay: the page shows it as upcoming and carries the payment day.
        $covered = self::item(3, ['status' => 'upcoming', 'type' => 'pausal', 'params' => ['paid_on' => '2099-03-12']]);
        self::assertNull(ReminderStages::stage($covered, 7));
        self::assertSame([], ReminderStages::weekly([$covered]));
    }

    public function testPureInformationIsSkippedButTheInsuranceSurchargeIsRemindedNeverAsOverdue(): void
    {
        foreach (['flat_tax_lost', 'income_tax_advance_info', 'vat_limit_immediate'] as $type) {
            $info = self::item(0, ['type' => $type, 'status' => 'info', 'info' => true]);
            self::assertNull(ReminderStages::stage($info, 7), $type);
            self::assertSame([], ReminderStages::weekly([$info]), $type);
        }
        foreach (['insurance_surcharge_social', 'insurance_surcharge_health'] as $type) {
            $surcharge = ['type' => $type, 'status' => 'info', 'info' => true];
            self::assertSame(ReminderStages::WINDOW, ReminderStages::stage(self::item(5, $surcharge), 7), $type);
            self::assertSame(ReminderStages::TODAY, ReminderStages::stage(self::item(0, $surcharge), 7), $type);
            self::assertNull(ReminderStages::stage(self::item(-1, $surcharge), 7), "$type is never overdue");
        }
    }

    public function testEachStageIsAnnouncedOncePerItemAndDueDate(): void
    {
        $item = self::item(5);
        $sent = [TimelineReminderRepository::stageKey('dph:2099-01', '2099-03-25', ReminderStages::WINDOW) => true];

        self::assertCount(1, ReminderStages::pending([$item], 7));
        self::assertSame([], ReminderStages::pending([$item], 7, $sent));
        // The next stage of the same item is new.
        self::assertSame(ReminderStages::TOMORROW, ReminderStages::pending([self::item(1)], 7, $sent)[0]['stage']);
        // A postponed item is announced again.
        self::assertCount(1, ReminderStages::pending([self::item(5, ['due_date' => '2099-04-25'])], 7, $sent));
    }

    public function testTheWeeklyOverviewCoversTodayAndTheNextThirteenDays(): void
    {
        $items = [];
        foreach ([-1, 0, 1, 7, 13, 14, 20] as $days) {
            $items[] = self::item($days, ['key' => "k:$days"]);
        }
        $items[] = self::item(3, ['key' => 'k:done', 'status' => 'done']);

        self::assertSame(['k:0', 'k:1', 'k:7', 'k:13'], array_column(ReminderStages::weekly($items), 'key'));
    }
}
