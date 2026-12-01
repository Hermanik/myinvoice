<?php

declare(strict_types=1);

namespace MyInvoice\Service\Timeline\Reminder;

use MyInvoice\Repository\TimelineReminderRepository;

/**
 * Which items of the computed timeline a reminder is about, and in which stage.
 *
 * An item asks for action unless it is done, covered by a standing order (paid, or still going to be paid), too old to
 * be claimed missed ("unverified") or informational. The two insurance surcharges are informational for the page (the
 * application cannot know whether there will be one) but they are payments with a date, so they are reminded too —
 * never as overdue, like on the page.
 *
 * Stages by the days left to the due date: below 0 `overdue`, 0 `today`, 1 `tomorrow`, 2 .. lead days `window`. Each is
 * announced once per item and due date. A run that was missed announces the stage the item is in on the next run, so
 * `window` is not lost when the exact lead day passed without a run.
 */
final class ReminderStages
{
    public const OVERDUE = 'overdue';
    public const TODAY = 'today';
    public const TOMORROW = 'tomorrow';
    public const WINDOW = 'window';

    /** The weekly overview covers today and the following days up to the Sunday of the next week. */
    public const WEEKLY_DAYS = 14;

    private const ACTIONABLE_INFO_TYPES = ['insurance_surcharge_social', 'insurance_surcharge_health'];

    /** @param array<string,mixed> $item a computed timeline item */
    public static function needsAction(array $item): bool
    {
        if (in_array($item['status'], ['done', 'unverified'], true)) {
            return false;
        }
        if (isset(((array) $item['params'])['paid_on'])) {
            return false; // a standing order covers it
        }
        return !$item['info'] || in_array($item['type'], self::ACTIONABLE_INFO_TYPES, true);
    }

    /** @param array<string,mixed> $item */
    public static function stage(array $item, int $leadDays): ?string
    {
        if (!self::needsAction($item)) {
            return null;
        }
        $days = (int) $item['days_left'];
        return match (true) {
            $days < 0 => $item['info'] ? null : self::OVERDUE,
            $days === 0 => self::TODAY,
            $days === 1 => self::TOMORROW,
            $days <= $leadDays => self::WINDOW,
            default => null,
        };
    }

    /**
     * The items with a stage that has not been announced yet.
     *
     * @param list<array<string,mixed>> $items
     * @param array<string, true> $sent set of {@see TimelineReminderRepository::stageKey()}
     * @return list<array{stage: string, item: array<string,mixed>}>
     */
    public static function pending(array $items, int $leadDays, array $sent = []): array
    {
        $out = [];
        foreach ($items as $item) {
            $stage = self::stage($item, $leadDays);
            if ($stage !== null && !isset($sent[TimelineReminderRepository::stageKey($item['key'], $item['due_date'], $stage)])) {
                $out[] = ['stage' => $stage, 'item' => $item];
            }
        }
        return $out;
    }

    /**
     * Everything open that is due in this week and the next one (the Monday overview).
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function weekly(array $items): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $i): bool => $i['days_left'] >= 0 && $i['days_left'] < self::WEEKLY_DAYS && self::needsAction($i),
        ));
    }
}
