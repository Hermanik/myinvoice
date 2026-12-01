<?php

declare(strict_types=1);

/**
 * MyInvoice.cz — cron-timeline-reminders
 *
 * E-mails each subscribed user a daily digest of the obligations timeline ("Harmonogram") of every supplier they may
 * read: overdue items, items due today and items entering their reminder window, on Monday also the overview of this
 * week and the next. At most one digest a day; nothing to announce means no e-mail. See
 * MyInvoice\Service\Timeline\Reminder\TimelineReminderService.
 *
 * Usage:
 *   php api/bin/cron-timeline-reminders.php
 *   php api/bin/cron-timeline-reminders.php --dry-run                    # print what would be sent, send nothing
 *   php api/bin/cron-timeline-reminders.php --dry-run --date=2026-12-14  # preview a run on another day
 *
 * Scheduling: daily at 07:00 Europe/Prague.
 *   - Linux/cron:        0 7 * * *, command: php api/bin/cron-timeline-reminders.php
 *   - Windows/Scheduler: daily 07:00, action: php.exe api\bin\cron-timeline-reminders.php
 */

if (PHP_SAPI !== 'cli') exit("CLI only.\n");
require __DIR__ . '/../vendor/autoload.php';

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TimelineReminderRepository;
use MyInvoice\Service\Cron\CronRun;
use MyInvoice\Service\Timeline\Reminder\TimelineReminderService;

$args = array_slice($argv, 1);
$dryRun = false;
$date = null;
foreach ($args as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--date=')) {
        $date = substr($arg, 7);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\nUsage: cron-timeline-reminders.php [--dry-run [--date=YYYY-MM-DD]]\n");
        exit(2);
    }
}
if ($date !== null) {
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
        fwrite(STDERR, "Invalid --date, expected YYYY-MM-DD.\n");
        exit(2);
    }
    if (!$dryRun) {
        fwrite(STDERR, "--date is only allowed with --dry-run.\n");
        exit(2);
    }
}

$container = Bootstrap::buildApp()->getContainer();
if (!$container->get(TimelineReminderRepository::class)->isAvailable()) {
    fwrite(STDERR, "Timeline reminders need migration 9016: php api/bin/migrate.php\n");
    exit(1);
}

// A dry run is a preview: it leaves no heartbeat, so the "Scheduled jobs" page does not take it for a run.
$run = $dryRun ? null : CronRun::start($container->get(Connection::class)->pdo(), 'cron-timeline-reminders');

$report = $container->get(TimelineReminderService::class)->run(new \DateTimeImmutable($date ?? 'today'), $dryRun);

if ($dryRun) {
    echo "DRY RUN for {$report['date']} — nothing is sent or recorded.\n";
    foreach ($report['digests'] as $digest) {
        echo "\nTo: {$digest['email']} (user {$digest['user_id']}, {$digest['role']}, {$digest['locale']})";
        echo " — supplier #{$digest['supplier_id']} {$digest['supplier']}\n";
        echo "Subject: {$digest['subject']}\n";
        foreach ($digest['sections'] as $section) {
            echo "  {$section['title']}\n";
            foreach ($section['items'] as $item) {
                $stage = $item['stage'] ?? 'weekly';
                echo "    {$item['due_date']}  {$stage}  {$item['title']}  [{$item['key']}]\n";
            }
        }
    }
    echo "\n" . count($report['digests']) . " e-mail(s) would be sent";
    echo $report['already_sent'] > 0 ? ", {$report['already_sent']} already sent that day.\n" : ".\n";
}

foreach ($report['details'] as $detail) {
    fwrite(STDERR, "[timeline-reminders] user {$detail['user_id']}, supplier {$detail['supplier_id']}: {$detail['error']}\n");
}

// The heartbeat report carries counts only, never addresses or item texts.
$summary = array_diff_key($report, ['digests' => 1]);
if (!$dryRun) {
    echo '[' . date('Y-m-d H:i:s') . '] timeline-reminders: ' . json_encode($summary, JSON_UNESCAPED_UNICODE) . "\n";
}

$failed = $report['errors'] > 0;
$run?->finish($failed ? 'error' : 'ok', $summary, $failed ? 'Some timeline reminders failed.' : null);
exit($failed ? 1 : 0);
