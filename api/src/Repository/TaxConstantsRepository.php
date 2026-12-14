<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\PausalSchedule;
use MyInvoice\Service\Tax\TaxConstants;

/**
 * Annual tax constants: DB override (table `tax_constants`, migration 0079)
 * with a fallback to the verified defaults in {@see TaxConstants}.
 *
 * Intent: the code holds a single verified source (TaxConstants), while an admin can override
 * annual values via the codebook without a new release. Override = one JSON row per year.
 */
final class TaxConstantsRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Effective constants for a year: the DB override takes precedence per key, missing
     * keys are filled in from the code default (an override stored by an older app version does not know
     * constants added later — without the merge it would "lose" them).
     *
     * A year unknown to both code and DB (typically a new year before release/copying of the
     * codebook) falls back to the nearest earlier known year INCLUDING its DB
     * override — an admin edit of the current year thus carries over to the next
     * year until it gets its own row.
     * @return array<string,mixed>
     */
    public function forYear(int $year): array
    {
        $override = $this->override($year);
        if ($override !== null) {
            return $this->merge(TaxConstants::forYear($year), $override, $year);
        }
        if (in_array($year, TaxConstants::availableYears(), true)) {
            return TaxConstants::forYear($year);
        }
        $fallback = $this->nearestKnownYear($year);
        $default = TaxConstants::forYear($fallback);
        $fallbackOverride = $this->override($fallback);
        return $fallbackOverride !== null ? $this->merge($default, $fallbackOverride, $year) : $default;
    }

    /**
     * Merge of the default with the override + recomputation of derived keys.
     *
     * `pausal_annual` is derived from `pausal_monthly`, so it is ALWAYS
     * recomputed after the merge — otherwise a stored copy (stale after a legislative change)
     * would silently override it. An override that knows only annual amounts (stored by an older
     * app version) keeps its annual value; the schedule is only derived alongside it.
     *
     * @param array<string,mixed> $default
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function merge(array $default, array $override, int $year): array
    {
        $legacy = !isset($override['pausal_monthly']) && isset($override['pausal_annual']);
        if ($legacy) {
            unset($default['pausal_monthly']);
        }
        return TaxConstants::withDerived(array_replace($default, $override), $year);
    }

    /**
     * Nearest earlier year known to code or DB; before the start of the history,
     * the oldest known (mirrors the fallback of {@see TaxConstants::forYear()}).
     */
    private function nearestKnownYear(int $year): int
    {
        $known = $this->knownYears();
        $below = array_filter($known, static fn (int $y): bool => $y < $year);
        return $below !== [] ? max($below) : min($known);
    }

    /**
     * Years with their own constants: the defaults in the code and the years with a DB override.
     * @return list<int>
     */
    public function knownYears(): array
    {
        $dbYears = array_map(
            'intval',
            $this->db->pdo()->query('SELECT year FROM tax_constants')->fetchAll(\PDO::FETCH_COLUMN)
        );
        return array_values(array_unique([...TaxConstants::availableYears(), ...$dbYears]));
    }

    /** KH limit for the A.4/A.5 and B.2/B.3 split (above → itemised, up to → summed). */
    public function khItemThreshold(int $year): float
    {
        return (float) $this->forYear($year)['kh_item_threshold'];
    }

    /** Standard VAT rate (§ 47 ZDPH) for the year — e.g. for RC self-assessment. */
    public function vatRateStandard(int $year): float
    {
        return (float) $this->forYear($year)['vat_rate_standard'];
    }

    /**
     * Threshold for the "standard vs reduced rate" bucket (EPO forms have exactly two
     * columns zakl_dane1/zakl_dane2) = midpoint between the year's rates. For 21/12 %
     * it is 16.5 — correctly classifies the historical reduced 15 % (< 16.5 → reduced),
     * and unlike the earlier hard-coded 20.5 it survives a change of the standard rate.
     */
    public function vatBucketThreshold(int $year): float
    {
        $c = $this->forYear($year);
        return ((float) $c['vat_rate_standard'] + (float) $c['vat_rate_reduced']) / 2.0;
    }

    /**
     * DB override for the year, or null if none.
     * @return array<string,mixed>|null
     */
    public function override(int $year): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT data FROM tax_constants WHERE year = ?');
        $stmt->execute([$year]);
        $json = $stmt->fetchColumn();
        if ($json === false || $json === null) {
            return null;
        }
        $data = json_decode((string) $json, true);
        return is_array($data) ? $data : null;
    }

    /**
     * List of years for the editor: union of default years and years with a DB override,
     * each with effective data and a flag whether it is an override.
     * @return list<array{year:int,is_override:bool,data:array<string,mixed>}>
     */
    public function listEffective(): array
    {
        $all = $this->knownYears();
        rsort($all);

        $out = [];
        foreach ($all as $year) {
            $override = $this->override($year);
            $out[] = [
                'year'        => $year,
                'is_override' => $override !== null,
                // Merge like forYear() — an old override must not "lose" in the editor
                // constants added later.
                'data'        => $override !== null
                    ? $this->merge(TaxConstants::forYear($year), $override, $year)
                    : TaxConstants::forYear($year),
            ];
        }
        return $out;
    }

    /**
     * Stores/overwrites the override for the year.
     *
     * If a monthly advance schedule is present, the annual amount is NOT STORED — it is
     * derived, and a stored copy would drift from reality after the next rate change.
     * @param array<string,mixed> $data
     */
    public function upsert(int $year, array $data): void
    {
        $data['year'] = $year; // consistent with the key
        if (isset($data['pausal_monthly'])) {
            $data['pausal_monthly'] = PausalSchedule::normalize($data['pausal_monthly']);
            unset($data['pausal_annual']);
        }
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->pdo()->prepare(
            'INSERT INTO tax_constants (year, data) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data)'
        )->execute([$year, $json]);
    }

    /** Deletes the override (reset to default). Returns true if the row existed. */
    public function reset(int $year): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM tax_constants WHERE year = ?');
        $stmt->execute([$year]);
        return $stmt->rowCount() > 0;
    }
}
