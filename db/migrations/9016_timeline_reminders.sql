-- E-mail reminders of the obligations timeline ("Harmonogram") — fork-private migration, 9xxx range.
--
--   timeline_reminder_settings  per user: whether the daily digest is sent, how many days ahead an item is announced
--                               and whether Monday's digest carries the two-week overview. A user without a row gets
--                               nothing: reminders are opt-in, the seed below turns them on for the admins that exist
--                               when the migration runs.
--   timeline_reminder_log       the reminder stages already sent (window / tomorrow / today / overdue) per user,
--                               supplier, item and due date, so a re-run never repeats one and a postponed item is
--                               announced again.
--   timeline_reminder_digests   the days a digest was sent per user and supplier (at most one a day).
--
-- Idempotence: CREATE TABLE IF NOT EXISTS + INSERT IGNORE (a choice the user has made is never overwritten).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS timeline_reminder_settings (
    user_id         BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    enabled         TINYINT(1) NOT NULL DEFAULT 0,
    lead_days       TINYINT UNSIGNED NOT NULL DEFAULT 7 COMMENT 'An item is announced this many days ahead (1-30)',
    weekly_overview TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Monday: everything open that is due in the next 14 days',
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_timeline_reminder_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS timeline_reminder_log (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NOT NULL,
    supplier_id INT UNSIGNED NOT NULL,
    item_key    VARCHAR(120) NOT NULL COMMENT 'Stable key of the timeline item, see ObligationTimelineService',
    due_date    DATE NOT NULL,
    stage       ENUM('window','tomorrow','today','overdue') NOT NULL,
    sent_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_timeline_reminder_stage (user_id, supplier_id, item_key, due_date, stage),
    CONSTRAINT fk_timeline_reminder_log_user     FOREIGN KEY (user_id)     REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_timeline_reminder_log_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS timeline_reminder_digests (
    user_id     BIGINT UNSIGNED NOT NULL,
    supplier_id INT UNSIGNED NOT NULL,
    sent_on     DATE NOT NULL,
    sent_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id, supplier_id, sent_on),
    CONSTRAINT fk_timeline_reminder_digest_user     FOREIGN KEY (user_id)     REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_timeline_reminder_digest_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO timeline_reminder_settings (user_id, enabled, lead_days, weekly_overview)
SELECT id, 1, 7, 1 FROM users WHERE role = 'admin';
