<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Persistence of the timeline e-mail reminders (migration 9016): the per-user settings, the reminder stages already
 * sent and the days a digest went out.
 */
final class TimelineReminderRepository
{
    public const DEFAULT_SETTINGS = ['enabled' => false, 'lead_days' => 7, 'weekly_overview' => true];

    /** Name of the server-wide lock of a sending run; the database name keeps two installations apart. */
    private const LOCK = "CONCAT(DATABASE(), ':timeline_reminders')";

    public function __construct(private readonly Connection $db) {}

    /** False before migration 9016 ran. */
    public function isAvailable(): bool
    {
        return $this->db->hasTable('timeline_reminder_settings');
    }

    /** @return array{enabled: bool, lead_days: int, weekly_overview: bool} the user's settings, or the defaults (off) */
    public function settings(int $userId): array
    {
        if (!$this->isAvailable()) {
            return self::DEFAULT_SETTINGS;
        }
        $stmt = $this->db->pdo()->prepare('SELECT enabled, lead_days, weekly_overview FROM timeline_reminder_settings WHERE user_id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false
            ? self::DEFAULT_SETTINGS
            : ['enabled' => (bool) $row['enabled'], 'lead_days' => (int) $row['lead_days'], 'weekly_overview' => (bool) $row['weekly_overview']];
    }

    public function saveSettings(int $userId, bool $enabled, int $leadDays, bool $weeklyOverview): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO timeline_reminder_settings (user_id, enabled, lead_days, weekly_overview)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), lead_days = VALUES(lead_days), weekly_overview = VALUES(weekly_overview)'
        )->execute([$userId, (int) $enabled, $leadDays, (int) $weeklyOverview]);
    }

    /**
     * Active users who switched the reminders on. Which suppliers each of them may read is decided by the caller.
     *
     * @return list<array{id:int, email:string, name:string, role:string, locale:string, lead_days:int, weekly_overview:bool}>
     */
    public function subscribers(): array
    {
        $rows = $this->db->pdo()->query(
            'SELECT u.id, u.email, u.name, u.role, u.locale, s.lead_days, s.weekly_overview
               FROM timeline_reminder_settings s
               JOIN users u ON u.id = s.user_id
              WHERE s.enabled = 1 AND u.is_active = 1
           ORDER BY u.id'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'email' => (string) $r['email'], 'name' => (string) $r['name'],
            'role' => (string) $r['role'], 'locale' => (string) $r['locale'],
            'lead_days' => (int) $r['lead_days'], 'weekly_overview' => (bool) $r['weekly_overview'],
        ], $rows);
    }

    /** @return array{email:string, name:string, locale:string}|null */
    public function recipient(int $userId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT email, name, locale FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Stages already sent to the user for items due since $dueFrom, as a set of {@see stageKey()}.
     *
     * @return array<string, true>
     */
    public function sentStages(int $userId, int $supplierId, string $dueFrom): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT item_key, due_date, stage FROM timeline_reminder_log WHERE user_id = ? AND supplier_id = ? AND due_date >= ?'
        );
        $stmt->execute([$userId, $supplierId, $dueFrom]);
        $sent = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sent[self::stageKey((string) $r['item_key'], (string) $r['due_date'], (string) $r['stage'])] = true;
        }
        return $sent;
    }

    public static function stageKey(string $itemKey, string $dueDate, string $stage): string
    {
        return "$itemKey|$dueDate|$stage";
    }

    public function digestSentOn(int $userId, int $supplierId, string $date): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM timeline_reminder_digests WHERE user_id = ? AND supplier_id = ? AND sent_on = ?');
        $stmt->execute([$userId, $supplierId, $date]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Records a digest that was sent: the day, and the stages it announced.
     *
     * @param list<array{key:string, due_date:string, stage:string}> $stages
     */
    public function recordDigest(int $userId, int $supplierId, string $date, array $stages): void
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT IGNORE INTO timeline_reminder_digests (user_id, supplier_id, sent_on) VALUES (?, ?, ?)')
                ->execute([$userId, $supplierId, $date]);
            $insert = $pdo->prepare(
                'INSERT IGNORE INTO timeline_reminder_log (user_id, supplier_id, item_key, due_date, stage) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($stages as $s) {
                $insert->execute([$userId, $supplierId, $s['key'], $s['due_date'], $s['stage']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Only one sending run at a time (the cron and a manual start would otherwise send the same digest twice). */
    public function acquireRunLock(): bool
    {
        return (int) $this->db->pdo()->query('SELECT GET_LOCK(' . self::LOCK . ', 0)')->fetchColumn() === 1;
    }

    public function releaseRunLock(): void
    {
        $this->db->pdo()->query('SELECT RELEASE_LOCK(' . self::LOCK . ')')->closeCursor();
    }
}
