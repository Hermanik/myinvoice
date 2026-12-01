<?php

declare(strict_types=1);

namespace MyInvoice\Service\Timeline\Reminder;

use MyInvoice\Bootstrap;
use MyInvoice\Service\Invoice\DescriptionPlaceholders;

/**
 * Server-side rendering of the timeline texts for e-mails.
 *
 * The timeline items carry codes and parameters; the wording lives in the web catalogue (`web/src/i18n/<locale>.json`,
 * key `timeline.*`), which ships with the application. Reading it here keeps one wording for the page and the e-mail.
 * The parameters are prepared the same way as `textParams()` of `web/src/utils/timeline.ts` — change both together.
 */
final class TimelineTexts
{
    private const MONEY_KEYS = ['limit', 'income', 'turnover', 'remaining', 'tax', 'paid', 'unpaid', 'paid_amount', 'diff'];
    private const NBSP = "\u{00a0}";
    private const WEEKDAYS = [
        'cs' => ['neděle', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota'],
        'en' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    ];

    /** @var array<string, array<string,mixed>> the `timeline` subtree by locale */
    private array $catalogues = [];

    public static function locale(string $locale): string
    {
        return $locale === 'en' ? 'en' : 'cs';
    }

    /** @param array<string,mixed> $item a computed timeline item */
    public function title(array $item, string $locale): string
    {
        if (isset($item['custom'])) {
            return (string) $item['custom']['title'];
        }
        return $this->text("item.{$item['type']}.title", $this->params($item, $locale), $locale) ?? (string) $item['type'];
    }

    /** What to do, the text of the card on the page. @param array<string,mixed> $item */
    public function what(array $item, string $locale): string
    {
        if (isset($item['custom'])) {
            return (string) ($item['custom']['note'] ?? '');
        }
        $params = (array) $item['params'];
        $variant = $params['reason'] ?? $params['frequency'] ?? $params['rule'] ?? null;
        $textParams = $this->params($item, $locale);
        $specific = $variant === null ? null : $this->text("item.{$item['type']}.what_{$variant}", $textParams, $locale);
        return $specific ?? $this->text("item.{$item['type']}.what", $textParams, $locale) ?? '';
    }

    /** A note of an item (`timeline.note.<code>`). @param array<string,mixed> $item */
    public function note(array $item, string $code, string $locale): string
    {
        return $this->text("note.$code", $this->params($item, $locale), $locale) ?? '';
    }

    /** "21. 12. 2026" / "12/21/2026" */
    public function date(string $ymd, string $locale): string
    {
        return (new \DateTimeImmutable($ymd))->format(self::locale($locale) === 'en' ? 'm/d/Y' : 'd. m. Y');
    }

    /** "21. 12." / "Dec 21" */
    public function shortDate(string $ymd, string $locale): string
    {
        return (new \DateTimeImmutable($ymd))->format(self::locale($locale) === 'en' ? 'M j' : 'j. n.');
    }

    /** "pondělí 21. 12. 2026" / "Monday 12/21/2026" */
    public function dayAndDate(string $ymd, string $locale): string
    {
        $weekday = self::WEEKDAYS[self::locale($locale)][(int) (new \DateTimeImmutable($ymd))->format('w')];
        return $weekday . ' ' . $this->date($ymd, $locale);
    }

    /** Whole crowns: "9 162 Kč" / "9,162 Kč". */
    public function money(float $amount, string $locale): string
    {
        return number_format($amount, 0, '.', self::locale($locale) === 'en' ? ',' : self::NBSP) . self::NBSP . 'Kč';
    }

    /**
     * Parameters of the catalogue texts of an item.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function params(array $item, string $locale): array
    {
        $p = (array) $item['params'];
        $out = $this->format($p, $locale);
        $out['due'] = $this->date($item['due_date'], $locale);
        $year = $p['year'] ?? null;
        if (is_int($year)) {
            $out['next_year'] = $year + 1;
        }
        if (is_string($p['band'] ?? null)) {
            $out['band_no'] = str_replace('band', '', $p['band']);
        }
        if (is_string($p['form'] ?? null)) {
            $out['form_label'] = $p['form'] === 'dppdp9' ? 'DPPO' : 'DPFO';
        }
        $period = $p['period'] ?? null;
        if ($period === 'monthly') {
            $out['period_text'] = $this->month((int) $p['year'], (int) $p['month'], $locale);
        } elseif ($period === 'quarterly') {
            $out['period_text'] = $this->text('quarter_label', ['q' => $p['quarter'], 'year' => $p['year']], $locale);
        }
        if (is_string($period) && preg_match('/^(\d{4})-(\d{2})$/', $period, $m) === 1) {
            $out['month_text'] = $this->month((int) $m[1], (int) $m[2], $locale);
        } elseif (is_int($year) && is_int($p['month'] ?? null)) {
            $out['month_text'] = $this->month($year, $p['month'], $locale);
        }
        if (is_array($p['claims'] ?? null)) {
            $out['claims_text'] = implode(', ', array_map(fn ($c): string => $this->text("claim.$c", [], $locale) ?? (string) $c, $p['claims']));
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed> dates as dates, the amounts named in MONEY_KEYS as CZK
     */
    private function format(array $params, string $locale): array
    {
        foreach ($params as $key => $value) {
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                $params[$key] = $this->date($value, $locale);
            } elseif ((is_int($value) || is_float($value)) && in_array($key, self::MONEY_KEYS, true)) {
                $params[$key] = $this->money((float) $value, $locale);
            }
        }
        return $params;
    }

    private function month(int $year, int $month, string $locale): string
    {
        return DescriptionPlaceholders::monthName(new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)), self::locale($locale)) . ' ' . $year;
    }

    /**
     * The catalogue text `timeline.<path>` with `{name}` parameters and vue-i18n `{'literal'}` escapes resolved, or
     * null when the catalogue has no such text.
     *
     * @param array<string,mixed> $params
     */
    private function text(string $path, array $params, string $locale): ?string
    {
        $node = $this->catalogue(self::locale($locale));
        foreach (explode('.', $path) as $key) {
            $node = is_array($node) ? ($node[$key] ?? null) : null;
        }
        if (!is_string($node)) {
            return null;
        }
        return (string) preg_replace_callback(
            "/\\{'([^']*)'\\}|\\{(\\w+)\\}/u",
            static function (array $m) use ($params): string {
                if (!isset($m[2])) {
                    return $m[1];
                }
                $value = $params[$m[2]] ?? '';
                return is_scalar($value) ? (string) $value : '';
            },
            $node,
        );
    }

    /** @return array<string,mixed> */
    private function catalogue(string $locale): array
    {
        if (!isset($this->catalogues[$locale])) {
            $file = Bootstrap::rootDir() . "/web/src/i18n/{$locale}.json";
            $json = is_file($file) ? file_get_contents($file) : false;
            if ($json === false) {
                // Without the catalogue the e-mail would consist of codes: fail loudly instead of sending that.
                throw new \RuntimeException("Timeline texts not found: $file");
            }
            $this->catalogues[$locale] = (array) (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['timeline'] ?? []);
        }
        return $this->catalogues[$locale];
    }
}
