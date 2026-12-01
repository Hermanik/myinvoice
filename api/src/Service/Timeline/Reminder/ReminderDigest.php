<?php

declare(strict_types=1);

namespace MyInvoice\Service\Timeline\Reminder;

use MyInvoice\Infrastructure\Config\Config;

/**
 * One reminder e-mail of one user and supplier: the sections with their rendered items and the subject. The result is
 * plain arrays, which is all the (user-editable, sandboxed) e-mail template may work with.
 */
final class ReminderDigest
{
    private const SECTION_TITLES = [
        'cs' => ['overdue' => 'Po termínu', 'today' => 'Dnes', 'soon' => 'Blíží se', 'weekly' => 'Tento a příští týden'],
        'en' => ['overdue' => 'Overdue', 'today' => 'Today', 'soon' => 'Coming up', 'weekly' => 'This week and next'],
    ];
    private const SECTION_OF_STAGE = [
        ReminderStages::OVERDUE  => 'overdue',
        ReminderStages::TODAY    => 'today',
        ReminderStages::TOMORROW => 'soon',
        ReminderStages::WINDOW   => 'soon',
    ];

    public function __construct(
        private readonly TimelineTexts $texts,
        private readonly Config $config,
    ) {}

    /**
     * @param list<array{stage: string, item: array<string,mixed>}> $pending items to announce ({@see ReminderStages::pending()})
     * @param list<array<string,mixed>> $weekly items of the weekly overview, empty when it is not part of this e-mail
     * @param string|null $supplierName shown when the user reads more than one supplier
     * @return array{
     *   subject: string,
     *   sections: list<array{code:string, title:string, items:list<array<string,mixed>>}>,
     *   timelineLink: string
     * }
     */
    public function compose(array $pending, array $weekly, string $locale, int $supplierId, ?string $supplierName = null): array
    {
        $locale = TimelineTexts::locale($locale);
        $bySection = ['overdue' => [], 'today' => [], 'soon' => [], 'weekly' => []];
        $announced = [];
        foreach ($pending as $p) {
            $bySection[self::SECTION_OF_STAGE[$p['stage']]][] = $this->item($p['item'], $locale, $supplierId) + ['stage' => $p['stage']];
            $announced[$p['item']['key']] = true;
        }
        foreach ($weekly as $item) {
            // An item already listed above is repeated as one line only.
            $bySection['weekly'][] = ['short' => isset($announced[$item['key']])] + $this->item($item, $locale, $supplierId);
        }

        $sections = [];
        foreach ($bySection as $code => $items) {
            if ($items !== []) {
                $sections[] = ['code' => $code, 'title' => self::SECTION_TITLES[$locale][$code], 'items' => $items];
            }
        }

        return [
            'subject'      => $this->subject($bySection, $locale, $supplierName),
            'sections'     => $sections,
            'timelineLink' => $this->link(['supplier' => $supplierId]),
        ];
    }

    /**
     * "Harmonogram: 1 po termínu, 2 úkoly – nejbližší 21. 12. Záloha na paušální daň za prosinec 2026"
     *
     * @param array<string, list<array<string,mixed>>> $bySection
     */
    private function subject(array $bySection, string $locale, ?string $supplierName): string
    {
        $overdue = count($bySection['overdue']);
        $open = [];
        foreach ([...$bySection['today'], ...$bySection['soon'], ...$bySection['weekly']] as $item) {
            $open[$item['key']] ??= $item;
        }
        usort($open, static fn (array $a, array $b): int => $a['due_date'] <=> $b['due_date']);

        $en = $locale === 'en';
        $parts = [];
        if ($overdue > 0) {
            $parts[] = $overdue . ($en ? ' overdue' : ' po termínu');
        }
        if ($open !== []) {
            $n = count($open);
            $noun = $en ? ($n === 1 ? 'task' : 'tasks') : ($n === 1 ? 'úkol' : ($n < 5 ? 'úkoly' : 'úkolů'));
            $parts[] = sprintf(
                $en ? '%d %s – next %s %s' : '%d %s – nejbližší %s %s',
                $n,
                $noun,
                $this->texts->shortDate($open[0]['due_date'], $locale),
                $open[0]['title'],
            );
        }
        $subject = ($en ? 'Timeline' : 'Harmonogram')
            . ($supplierName === null ? '' : " ($supplierName)")
            . ': '
            . ($parts === [] ? ($en ? 'nothing needs attention' : 'nic nečeká') : implode(', ', $parts));

        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $subject));
    }

    /**
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function item(array $item, string $locale, int $supplierId): array
    {
        $nonWorkingDay = in_array('non_working_day', array_column($item['notes'], 'code'), true);
        return [
            'key'       => $item['key'],
            'due_date'  => $item['due_date'],
            'title'     => $this->texts->title($item, $locale),
            'date'      => $this->texts->dayAndDate($item['due_date'], $locale),
            'what'      => $this->texts->what($item, $locale),
            'warning'   => $nonWorkingDay ? $this->texts->note($item, 'non_working_day', $locale) : null,
            'amount'    => $item['amount'] === null ? null : $this->texts->money((float) $item['amount'], $locale),
            'estimated' => (bool) $item['amount_estimated'],
            'legal'     => $item['legal'],
            'link'      => $this->link(['item' => $item['key'], 'date' => $item['due_date'], 'supplier' => $supplierId]),
            'short'     => false,
        ];
    }

    /** @param array<string, string|int> $query */
    private function link(array $query): string
    {
        return rtrim((string) $this->config->get('app.url', ''), '/') . '/timeline?' . http_build_query($query);
    }
}
