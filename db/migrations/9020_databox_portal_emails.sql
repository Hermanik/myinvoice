-- Attachments of received data messages taken from the "Portál občana" notification e-mails — fork-private migration, 9xxx range.
--
-- A box watched by the ISDS notification e-mails only never holds the content of a message. The citizen portal (Portál
-- občana) can mail the files of every delivered message as attachments of its own notification; the application stores
-- them here and assigns each e-mail to the message it belongs to. The e-mail names the box but not the message, so an
-- e-mail may wait for its message (message_id NULL).
--
-- databox_portal_emails.match_basis   why the e-mail belongs to the message: 'acceptance_time' = the portal created it
--                                     within moments of the delivery, 'only_candidate' = no other message of the box comes
--                                     into question, 'manual' = the owner assigned it
-- databox_portal_emails.auto_match    0 = the owner took the e-mail away from a message: never assigned automatically again
-- databox_portal_files                the attachments of the e-mail, in their original order
--
-- Idempotence: CREATE TABLE IF NOT EXISTS only. Re-run safe.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS databox_portal_emails (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    databox_id   INT UNSIGNED NOT NULL,
    message_id   BIGINT UNSIGNED NULL COMMENT 'The received message the files belong to, NULL = not assigned (yet)',
    sent_at      DATETIME NOT NULL COMMENT 'Signed Date header: the message had been delivered by then',
    match_basis  ENUM('acceptance_time','only_candidate','manual') NULL,
    auto_match   TINYINT(1) NOT NULL DEFAULT 1,
    content_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of the signed date and body; recognises the same e-mail under another Message-ID',
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_databox_portal_email (databox_id, content_hash),
    UNIQUE KEY uq_databox_portal_email_message (message_id),
    CONSTRAINT fk_databox_portal_emails_box     FOREIGN KEY (databox_id) REFERENCES databoxes(id)        ON DELETE CASCADE,
    CONSTRAINT fk_databox_portal_emails_message FOREIGN KEY (message_id) REFERENCES databox_messages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS databox_portal_files (
    portal_email_id BIGINT UNSIGNED NOT NULL,
    position        SMALLINT UNSIGNED NOT NULL COMMENT 'Zero-based order of the attachment in the e-mail',
    name            VARCHAR(255) NOT NULL,
    content         LONGBLOB NOT NULL,
    size_bytes      INT UNSIGNED NOT NULL,
    sha256          CHAR(64) NOT NULL,

    PRIMARY KEY (portal_email_id, position),
    CONSTRAINT fk_databox_portal_files_email FOREIGN KEY (portal_email_id) REFERENCES databox_portal_emails(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
