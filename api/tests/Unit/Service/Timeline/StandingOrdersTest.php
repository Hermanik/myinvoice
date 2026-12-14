<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Timeline;

use MyInvoice\Service\Timeline\StandingOrders;
use PHPUnit\Framework\TestCase;

/**
 * Which items a standing order pays and when: the payment day of the order, clamped to the length of the month, in the
 * latest month in which it is not after the due date (for a monthly obligation paid for the current month not after
 * the end of its month either), or in the month after the obligation's one for an order paying the previous month;
 * inside the validity window of the order. Synthetic dates.
 */
final class StandingOrdersTest extends TestCase
{
    /** @return array{id:int, type:string, amount:float, day_of_month:int, pays_for:string, valid_from:string, valid_to:?string} */
    private function order(int $day = 12, float $amount = 9984.0, string $type = 'pausal', string $from = '2097-01-01', ?string $to = null, int $id = 1, string $paysFor = 'current'): array
    {
        return ['id' => $id, 'type' => $type, 'amount' => $amount, 'day_of_month' => $day, 'pays_for' => $paysFor, 'valid_from' => $from, 'valid_to' => $to];
    }

    /** @return array<string,mixed> a flat-tax advance item for the month of its due date (due on the 20th) */
    private static function pausal(string $due, ?float $amount): array
    {
        return ['type' => 'pausal', 'due_date' => $due, 'amount' => $amount, 'params' => ['year' => (int) substr($due, 0, 4), 'month' => (int) substr($due, 5, 2), 'band' => 'band1']];
    }

    /** @return array<string,mixed> a health insurance advance item for $period, due on the 8th of the next month */
    private static function health(string $period): array
    {
        $due = (new \DateTimeImmutable("$period-08"))->modify('+1 month')->format('Y-m-d');
        return ['type' => 'insurance_advance_health', 'due_date' => $due, 'amount' => 3488.0, 'params' => ['period' => $period, 'year' => (int) substr($period, 0, 4), 'month' => (int) substr($period, 5, 2)]];
    }

    public function testPaymentDayIsInTheMonthOfTheDueDateWhenNotAfterIt(): void
    {
        // The flat-tax advance is due on the 20th; an order on the 12th pays it on 12. 10.
        self::assertSame('2097-10-12', StandingOrders::paymentDate(12, '2097-10-20'));
        self::assertSame('2097-10-20', StandingOrders::paymentDate(20, '2097-10-20'), 'the due date itself is in time');
    }

    public function testPaymentDayFallsBackToThePreviousMonthWhenItIsAfterTheDueDate(): void
    {
        // The health advance is due on the 8th: the order of the 12th paid it on the 12th of the month before.
        self::assertSame('2097-09-12', StandingOrders::paymentDate(12, '2097-10-08'));
        self::assertSame('2096-12-12', StandingOrders::paymentDate(12, '2097-01-08'), 'across the year end');
    }

    public function testDayBeyondTheEndOfAMonthIsTheLastDayOfIt(): void
    {
        self::assertSame('2098-02-28', StandingOrders::paymentDate(31, '2098-03-01'), 'February 2098 has 28 days');
        self::assertSame('2096-02-29', StandingOrders::paymentDate(31, '2096-03-01'), 'a leap year');
        self::assertSame('2098-02-28', StandingOrders::paymentDate(31, '2098-02-28'), 'the clamped day is in the due month itself');
        self::assertSame('2098-01-31', StandingOrders::paymentDate(31, '2098-02-27'), 'the 28th is after the 27th, so the month before');
        self::assertSame('2097-04-30', StandingOrders::paymentDate(31, '2097-05-08'), 'April has 30 days');
    }

    public function testAMonthlyObligationIsPaidInItsMonthOrInTheNextOne(): void
    {
        // The health advance for January 2097 is due on 8. 2.; an order on the 5th paying the current month pays it on
        // 5. 1., one paying the previous month on 5. 2.
        self::assertSame('2097-01-05', StandingOrders::paymentDate(5, '2097-02-08', '2097-01', 'current'));
        self::assertSame('2097-02-05', StandingOrders::paymentDate(5, '2097-02-08', '2097-01', 'previous'));
        self::assertSame('2097-12-05', StandingOrders::paymentDate(5, '2098-01-08', '2097-12', 'current'), 'more than 31 days before the due date');
        self::assertSame('2098-01-05', StandingOrders::paymentDate(5, '2098-01-08', '2097-12', 'previous'), 'across the year end');
        self::assertSame('2097-02-28', StandingOrders::paymentDate(31, '2097-03-08', '2097-02', 'current'), 'clamped to the length of the month');
        // The flat-tax advance is due on the 20th of its own month: an order on the 25th pays it ahead, on the 25th
        // of the month before.
        self::assertSame('2097-09-25', StandingOrders::paymentDate(25, '2097-10-20', '2097-10', 'current'));
        self::assertSame('2097-10-12', StandingOrders::paymentDate(12, '2097-10-20', '2097-10', 'current'));
    }

    public function testAPaymentAfterTheDueDatePaysNothing(): void
    {
        // The social advance for January is due on 31. 1. and the health one on 8. 2.: paying them for the previous
        // month on 5. 2. and on 10. 2. is late.
        self::assertNull(StandingOrders::paymentDate(5, '2097-01-31', '2097-01', 'previous'));
        self::assertNull(StandingOrders::paymentDate(10, '2097-02-08', '2097-01', 'previous'));
        self::assertSame('2097-02-08', StandingOrders::paymentDate(8, '2097-02-08', '2097-01', 'previous'), 'the due date itself is in time');
    }

    public function testTheHealthAdvanceIsPaidForTheMonthTheOrderSays(): void
    {
        $current = StandingOrders::cover(self::health('2097-01'), [$this->order(5, 3488.0, 'insurance_health')], '2097-02-20');
        self::assertSame('2097-01-05', $current['paid_on']);

        $previous = StandingOrders::cover(self::health('2097-01'), [$this->order(5, 3488.0, 'insurance_health', paysFor: 'previous')], '2097-02-20');
        self::assertSame('2097-02-05', $previous['paid_on']);

        // An order for the current month valid from 6. 1. 2097 first pays the advance for February (5. 2.), so the
        // advance for December 2096 (due 8. 1. 2097) is not covered.
        self::assertNull(StandingOrders::cover(self::health('2096-12'), [$this->order(5, 3488.0, 'insurance_health', '2097-01-06')], '2097-02-20'));
    }

    public function testOrderMustBeValidOnThePaymentDayNotOnTheDueDate(): void
    {
        $orders = [$this->order(12, 9984.0, 'pausal', '2097-10-01', '2097-10-15')];
        self::assertSame('2097-10-12', StandingOrders::match($orders, 'pausal', '2097-10-20')['paid_on'], 'paid on the 12th, inside the window');

        self::assertNull(StandingOrders::match([$this->order(12, 9984.0, 'pausal', '2097-10-13')], 'pausal', '2097-10-20'), 'started after the payment day');
        self::assertNull(StandingOrders::match([$this->order(12, 9984.0, 'pausal', '2097-01-01', '2097-10-11')], 'pausal', '2097-10-20'), 'ended before it');
        self::assertNotNull(StandingOrders::match([$this->order(12, 9984.0, 'pausal', '2097-10-12', '2097-10-12')], 'pausal', '2097-10-20'), 'both ends of the window are inclusive');
    }

    public function testOnlyAnOrderOfTheSameTypeCovers(): void
    {
        $orders = [$this->order(12, 3000.0, 'insurance_health')];
        self::assertNull(StandingOrders::match($orders, 'pausal', '2097-10-20'));
        self::assertNull(StandingOrders::match($orders, 'insurance_social', '2097-10-20'));
        self::assertSame(3000.0, StandingOrders::match($orders, 'insurance_health', '2097-10-20')['amount']);
    }

    public function testTheNewestOrderWinsAndTheIdBreaksATie(): void
    {
        $old = $this->order(12, 9984.0, 'pausal', '2097-01-01', null, 1);
        $new = $this->order(12, 9162.0, 'pausal', '2097-07-01', null, 2);
        self::assertSame(2, StandingOrders::match([$old, $new], 'pausal', '2097-10-20')['order_id']);
        self::assertSame(2, StandingOrders::match([$new, $old], 'pausal', '2097-10-20')['order_id'], 'not a matter of the order in the list');
        self::assertSame(1, StandingOrders::match([$old, $new], 'pausal', '2097-06-20')['order_id'], 'the new one is not valid yet');

        $twin = $this->order(12, 5000.0, 'pausal', '2097-07-01', null, 3);
        self::assertSame(3, StandingOrders::match([$new, $twin], 'pausal', '2097-10-20')['order_id']);
    }

    public function testPaymentInThePastIsPaid(): void
    {
        $item = self::pausal('2097-10-20', 9984.0);
        $cover = StandingOrders::cover($item, [$this->order()], '2097-11-09');

        self::assertSame(['order_id' => 1, 'paid_on' => '2097-10-12', 'amount' => 9984.0, 'paid' => true, 'notes' => []], $cover);
    }

    public function testPaymentTodayIsPaidAndInTheFutureIsOnlyScheduled(): void
    {
        $item = self::pausal('2097-12-20', 9984.0);

        self::assertTrue(StandingOrders::cover($item, [$this->order()], '2097-12-12')['paid'], 'the payment day itself');
        $future = StandingOrders::cover($item, [$this->order()], '2097-11-09');
        self::assertFalse($future['paid']);
        self::assertSame('2097-12-12', $future['paid_on']);
        self::assertSame([['code' => 'standing_order_scheduled']], $future['notes']);
    }

    public function testAHigherOrderIsAnOverpaymentAndALowerOneAShortfall(): void
    {
        $item = self::pausal('2097-10-20', 9162.0);

        $over = StandingOrders::cover($item, [$this->order(12, 9984.0)], '2097-11-09');
        self::assertSame([['code' => 'standing_order_overpaid', 'params' => ['diff' => 822.0]]], $over['notes']);

        $under = StandingOrders::cover($item, [$this->order(12, 9000.0)], '2097-11-09');
        self::assertSame([['code' => 'standing_order_underpaid', 'params' => ['diff' => 162.0]]], $under['notes']);

        // A payment to come carries both notes.
        $both = StandingOrders::cover($item, [$this->order(12, 9984.0)], '2097-10-01');
        self::assertSame(['standing_order_scheduled', 'standing_order_overpaid'], array_column($both['notes'], 'code'));
    }

    public function testADifferenceUnderACrownAndAnUnknownAmountAreNotReported(): void
    {
        $item = self::pausal('2097-10-20', 9984.0);
        self::assertSame([], StandingOrders::cover($item, [$this->order(12, 9984.4)], '2097-11-09')['notes']);
        self::assertSame([], StandingOrders::cover(['amount' => null] + $item, [$this->order(12, 5.0)], '2097-11-09')['notes'], 'an item without an expected amount has nothing to compare with');
    }

    public function testEachPayableItemTypeMapsToItsOrderTypeAndOthersToNone(): void
    {
        $orders = [];
        foreach (StandingOrders::TYPES as $i => $type) {
            $orders[] = $this->order(12, 100.0, $type, '2097-01-01', null, $i + 1);
        }
        foreach (StandingOrders::ITEM_TYPES as $itemType => $orderType) {
            $cover = StandingOrders::cover(['type' => $itemType, 'due_date' => '2097-10-20', 'amount' => 100.0, 'params' => ['year' => 2097, 'month' => 10]], $orders, '2097-11-09');
            self::assertNotNull($cover, $itemType);
            self::assertSame(array_search($orderType, StandingOrders::TYPES, true) + 1, $cover['order_id'], $itemType);
        }
        self::assertNull(StandingOrders::cover(['type' => 'dph', 'due_date' => '2097-10-20', 'amount' => 100.0], $orders, '2097-11-09'));
        self::assertNull(StandingOrders::cover(self::pausal('2097-10-20', 1.0), [], '2097-11-09'));
    }
}
