<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Databox\EmailNotice\PortalNotice;

/**
 * E-mails of the citizen portal (Portál občana) with the files of received data messages, and the message each of them
 * belongs to (tables databox_portal_emails, databox_portal_files). A message has at most one such e-mail.
 */
final class DataboxPortalEmailRepository
{
    public const BASIS_ACCEPTANCE_TIME = 'acceptance_time';
    public const BASIS_ONLY_CANDIDATE = 'only_candidate';
    public const BASIS_MANUAL = 'manual';

    /** The portal dates its e-mail moments after the delivery; also the tolerance between the two clocks. */
    public const DELIVERY_TOLERANCE_SECONDS = 120;
    /** The portal has been seen to send the files a month after the message arrived. */
    public const MAX_AGE_DAYS = 45;

    public function __construct(private readonly Connection $db) {}

    /**
     * Keep the files of an e-mail, not assigned to any message yet.
     *
     * @param \DateTimeInterface $sentAt {@see PortalNotice::$sentAt} in the application time zone
     * @return bool false when the box already has this e-mail
     */
    public function store(int $boxId, PortalNotice $notice, \DateTimeInterface $sentAt): bool
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO databox_portal_emails (databox_id, sent_at, content_hash) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
            $insert->execute([$boxId, $sentAt->format('Y-m-d H:i:s'), $notice->contentHash]);
            $isNew = $insert->rowCount() === 1;
            if ($isNew) {
                $emailId = (int) $pdo->lastInsertId();
                $file = $pdo->prepare('INSERT INTO databox_portal_files (portal_email_id, position, name, content, size_bytes, sha256) VALUES (?, ?, ?, ?, ?, ?)');
                foreach ($notice->files as $position => ['name' => $name, 'bytes' => $bytes]) {
                    $file->bindValue(1, $emailId, \PDO::PARAM_INT);
                    $file->bindValue(2, $position, \PDO::PARAM_INT);
                    $file->bindValue(3, mb_substr($name, 0, 255));
                    $file->bindValue(4, $bytes, \PDO::PARAM_LOB);
                    $file->bindValue(5, strlen($bytes), \PDO::PARAM_INT);
                    $file->bindValue(6, hash('sha256', $bytes));
                    $file->execute();
                }
            }
            $pdo->commit();
            return $isNew;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Assign the waiting e-mails of the supplier to the messages they belong to. The e-mail names only the box, so:
     *  1. the one message delivered within moments of the e-mail, when the delivery time is known, otherwise
     *  2. the only message the e-mail can belong to at all: in the box by then, not older than {@see MAX_AGE_DAYS}, not
     *     known to be delivered later, without an e-mail of its own.
     * Anything else stays waiting for the owner - a wrong attachment is worse than a missing one.
     */
    public function assignWaiting(int $supplierId): int
    {
        $pdo = $this->db->pdo();
        // A delivery time learned later (an uploaded ZFO) can prove an assignment wrong: the files cannot precede the delivery.
        $pdo->prepare(
            'UPDATE databox_portal_emails p JOIN databoxes b ON b.id = p.databox_id JOIN databox_messages m ON m.id = p.message_id
                SET p.message_id = NULL, p.match_basis = NULL
              WHERE b.supplier_id = ? AND p.match_basis = ? AND m.acceptance_time > p.sent_at + INTERVAL ' . self::DELIVERY_TOLERANCE_SECONDS . ' SECOND'
        )->execute([$supplierId, self::BASIS_ONLY_CANDIDATE]);

        $assigned = 0;
        do {
            // Every assignment narrows the choice for the e-mails left, so go on until a round brings nothing.
            $before = $assigned;
            $waiting = $pdo->prepare(
                'SELECT p.id FROM databox_portal_emails p JOIN databoxes b ON b.id = p.databox_id
                  WHERE b.supplier_id = ? AND p.message_id IS NULL AND p.auto_match = 1 ORDER BY p.sent_at, p.id'
            );
            $waiting->execute([$supplierId]);
            foreach ($waiting->fetchAll(\PDO::FETCH_COLUMN) as $emailId) {
                $match = $this->match((int) $emailId);
                if ($match !== null) {
                    $this->assign((int) $emailId, $match['message_id'], $match['basis']);
                    $assigned++;
                }
            }
        } while ($assigned > $before);
        return $assigned;
    }

    /** @return array{message_id:int, basis:string}|null */
    private function match(int $emailId): ?array
    {
        $tolerance = self::DELIVERY_TOLERANCE_SECONDS;
        $stmt = $this->db->pdo()->prepare(
            "SELECT m.id, (m.acceptance_time >= p.sent_at - INTERVAL {$tolerance} SECOND) AS at_delivery
               FROM databox_portal_emails p
               JOIN databox_messages m ON m.databox_id = p.databox_id AND m.direction = 'received'
              WHERE p.id = ?
                AND m.delivery_time BETWEEN p.sent_at - INTERVAL " . self::MAX_AGE_DAYS . " DAY AND p.sent_at + INTERVAL {$tolerance} SECOND
                AND (m.acceptance_time IS NULL OR m.acceptance_time <= p.sent_at + INTERVAL {$tolerance} SECOND)
                AND NOT EXISTS (SELECT 1 FROM databox_portal_emails o WHERE o.message_id = m.id)"
        );
        $stmt->execute([$emailId]);
        $candidates = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $atDelivery = array_values(array_filter($candidates, static fn (array $c): bool => (bool) $c['at_delivery']));
        return match (true) {
            count($atDelivery) === 1 => ['message_id' => (int) $atDelivery[0]['id'], 'basis' => self::BASIS_ACCEPTANCE_TIME],
            count($candidates) === 1 => ['message_id' => (int) $candidates[0]['id'], 'basis' => self::BASIS_ONLY_CANDIDATE],
            default => null,
        };
    }

    public function assign(int $emailId, int $messageId, string $basis): void
    {
        $this->db->pdo()->prepare('UPDATE databox_portal_emails SET message_id = ?, match_basis = ? WHERE id = ?')->execute([$messageId, $basis, $emailId]);
    }

    /** The owner says the files belong elsewhere: from now on only the owner assigns this e-mail. */
    public function unassign(int $messageId): void
    {
        $this->db->pdo()->prepare('UPDATE databox_portal_emails SET message_id = NULL, match_basis = NULL, auto_match = 0 WHERE message_id = ?')->execute([$messageId]);
    }

    /** E-mails that still wait for their message; the ones past {@see MAX_AGE_DAYS} are given up. */
    public function countWaiting(int $supplierId, \DateTimeImmutable $now): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM databox_portal_emails p JOIN databoxes b ON b.id = p.databox_id
              WHERE b.supplier_id = ? AND p.message_id IS NULL AND p.sent_at > ? - INTERVAL ' . self::MAX_AGE_DAYS . ' DAY'
        );
        $stmt->execute([$supplierId, $now->format('Y-m-d H:i:s')]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{id:int, sent_at:string, match_basis:?string, files:list<array{index:int, name:string, size:int}>}|null */
    public function ofMessage(int $messageId): ?array
    {
        return $this->emails('p.message_id = ?', [$messageId])[0] ?? null;
    }

    /**
     * Waiting e-mails that can belong to a message put into the box at $deliveredToBox, newest first.
     *
     * @return list<array{id:int, sent_at:string, match_basis:?string, files:list<array{index:int, name:string, size:int}>}>
     */
    public function waitingFor(int $boxId, string $deliveredToBox): array
    {
        return $this->emails(
            'p.databox_id = ? AND p.message_id IS NULL AND p.sent_at >= ? - INTERVAL ' . self::DELIVERY_TOLERANCE_SECONDS . ' SECOND',
            [$boxId, $deliveredToBox],
        );
    }

    /**
     * @param list<int|string> $params
     * @return list<array{id:int, sent_at:string, match_basis:?string, files:list<array{index:int, name:string, size:int}>}>
     */
    private function emails(string $where, array $params): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.id, p.sent_at, p.match_basis, f.position, f.name, f.size_bytes
               FROM databox_portal_emails p JOIN databox_portal_files f ON f.portal_email_id = p.id
              WHERE {$where} ORDER BY p.sent_at DESC, p.id DESC, f.position"
        );
        $stmt->execute($params);
        $emails = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $emails[$id] ??= ['id' => $id, 'sent_at' => (string) $row['sent_at'], 'match_basis' => $row['match_basis'], 'files' => []];
            $emails[$id]['files'][] = ['index' => (int) $row['position'], 'name' => (string) $row['name'], 'size' => (int) $row['size_bytes']];
        }
        return array_values($emails);
    }

    /** @return array{name:string, bytes:string}|null one file of the e-mail assigned to the message */
    public function file(int $messageId, int $index): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT f.name, f.content FROM databox_portal_files f JOIN databox_portal_emails p ON p.id = f.portal_email_id WHERE p.message_id = ? AND f.position = ?'
        );
        $stmt->execute([$messageId, $index]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['name' => (string) $row['name'], 'bytes' => (string) $row['content']];
    }
}
