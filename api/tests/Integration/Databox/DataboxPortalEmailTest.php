<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Databox;

use MyInvoice\Action\Databox\DataboxMessageAction;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Databox\DataboxException;
use MyInvoice\Service\Databox\EmailNotice\PortalNotice;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Tests\Support\Databox\DataboxIntegrationTestCase;
use MyInvoice\Tests\Support\Databox\DatovkaNoticeFixtures as F;
use MyInvoice\Tests\Support\Databox\ZfoFixtures as Z;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Files mailed by the citizen portal: which message they are assigned to, and what the owner and the accountant then see.
 * Synthetic boxes, messages and files only.
 */
final class DataboxPortalEmailTest extends DataboxIntegrationTestCase
{
    /** @var array<string,mixed> */
    private array $box = [];

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->db->pdo()->query("SHOW TABLES LIKE 'databox_portal_emails'")->fetch() === false) {
            $this->markTestSkipped('Migration 9020 (e-mails of the citizen portal) was not applied.');
        }
        $this->box = $this->connectEmailBox();
    }

    /** A received message known from its notice; $accepted = when it was delivered, as an uploaded ZFO would tell. */
    private function message(string $dmId, string $inBoxAt, ?string $accepted = null, ?int $boxId = null): int
    {
        $id = $this->messages->insertFromEmailNotice($boxId ?? $this->box['id'], [
            'dm_id' => $dmId, 'sender_box_id' => F::SENDER_BOX, 'sender_name' => 'Synthetic office', 'sender_type' => null,
            'recipient_box_id' => F::RECIPIENT_BOX, 'recipient_name' => 'Synthetic recipient', 'annotation' => 'Synthetic ' . $dmId,
            'delivery_time' => new \DateTimeImmutable($inBoxAt),
        ], new \DateTimeImmutable($inBoxAt))['id'];
        if ($accepted !== null) {
            $this->messages->updateState($id, 7, null, new \DateTimeImmutable($accepted));
        }
        return $id;
    }

    private function email(string $sentAt, string $file, ?int $boxId = null): void
    {
        $at = new \DateTimeImmutable($sentAt);
        $notice = new PortalNotice(F::RECIPIENT_BOX, $at, [['name' => $file, 'bytes' => 'bytes of ' . $file]], hash('sha256', $sentAt . $file));
        self::assertTrue($this->portalEmails->store($boxId ?? $this->box['id'], $notice, $at));
    }

    private function assign(): int
    {
        return $this->portalEmails->assignWaiting($this->supplierId);
    }

    /** @return array{?string, ?string} the name of the file the message got and why */
    private function fileOf(int $messageId): array
    {
        $email = $this->portalEmails->ofMessage($messageId);
        return [$email['files'][0]['name'] ?? null, $email['match_basis'] ?? null];
    }

    public function testTheMessageDeliveredAtThatMomentGetsTheFiles(): void
    {
        $earlier = $this->message('7700001', '2026-11-02 08:00:00', '2026-11-03 10:00:00');
        $delivered = $this->message('7700002', '2026-11-04 08:00:00', '2026-11-05 10:00:00');
        $unknown = $this->message('7700003', '2026-11-05 08:00:00');
        $this->email('2026-11-05 10:00:01', 'a.pdf');

        self::assertSame(1, $this->assign());
        self::assertSame(['a.pdf', 'acceptance_time'], $this->fileOf($delivered));
        self::assertSame([null, null], $this->fileOf($earlier));
        self::assertSame([null, null], $this->fileOf($unknown));
        self::assertSame(0, $this->assign(), 'nothing is left to do');
    }

    public function testTheOnlyMessageThatComesIntoQuestionGetsTheFiles(): void
    {
        $otherBox = $this->connectEmailBox(Z::boxId('tstper'));
        $ancient = $this->message('7700010', '2026-08-01 08:00:00');
        $message = $this->message('7700011', '2026-10-06 08:00:00');
        $later = $this->message('7700012', '2026-11-05 12:00:00');
        $this->message('7700013', '2026-11-04 08:00:00', null, $otherBox['id']);
        $this->email('2026-11-05 10:00:00', 'month-later.pdf');

        self::assertSame(1, $this->assign());
        self::assertSame(['month-later.pdf', 'only_candidate'], $this->fileOf($message));
        self::assertSame([null, null], $this->fileOf($ancient), 'too old');
        self::assertSame([null, null], $this->fileOf($later), 'not in the box yet');
    }

    public function testAnAssignmentNarrowsTheChoiceForTheNextEmail(): void
    {
        $first = $this->message('7700020', '2026-11-02 08:00:00');
        $second = $this->message('7700021', '2026-11-04 08:00:00', '2026-11-05 10:00:00');
        $this->email('2026-11-05 09:00:00', 'first.pdf');
        $this->email('2026-11-05 10:00:00', 'second.pdf');

        self::assertSame(2, $this->assign());
        self::assertSame(['first.pdf', 'only_candidate'], $this->fileOf($first));
        self::assertSame(['second.pdf', 'acceptance_time'], $this->fileOf($second));
    }

    public function testTwoPossibleMessagesAreLeftToTheOwner(): void
    {
        $a = $this->message('7700030', '2026-11-02 08:00:00');
        $b = $this->message('7700031', '2026-11-03 08:00:00');
        $this->email('2026-11-05 10:00:00', 'one.pdf');
        $this->email('2026-11-05 10:00:01', 'two.pdf');

        self::assertSame(0, $this->assign());
        self::assertSame(2, $this->portalEmails->countWaiting($this->supplierId, new \DateTimeImmutable('2026-11-06')));
        self::assertSame(0, $this->portalEmails->countWaiting($this->supplierId, new \DateTimeImmutable('2027-02-06')), 'given up after a while');

        $detail = $this->messageService->detail($this->supplierId, $a);
        self::assertNull($detail['attachments']);
        self::assertNull($detail['attachments_source']);
        self::assertSame([['two.pdf'], ['one.pdf']], array_map(static fn (array $e): array => array_column($e['files'], 'name'), $detail['portal_waiting']));

        // The owner decides about one, the other one has then a single message left.
        $detail = $this->messageService->assignPortalEmail($this->supplierId, $a, $detail['portal_waiting'][0]['id']);
        self::assertSame('portal', $detail['attachments_source']);
        self::assertSame('manual', $detail['portal_match_basis']);
        self::assertSame([], $detail['portal_waiting']);
        self::assertSame(['two.pdf', 'manual'], $this->fileOf($a));
        self::assertSame(['one.pdf', 'only_candidate'], $this->fileOf($b));
    }

    public function testAnEmailTakenAwayByTheOwnerIsNeverAssignedAutomaticallyAgain(): void
    {
        $message = $this->message('7700040', '2026-11-02 08:00:00');
        $this->email('2026-11-05 10:00:00', 'wrong.pdf');
        $this->assign();

        $detail = $this->messageService->unassignPortalEmail($this->supplierId, $message);

        self::assertNull($detail['attachments']);
        self::assertCount(1, $detail['portal_waiting'], 'the owner may still change the mind');
        self::assertSame(0, $this->assign());
        self::assertSame([null, null], $this->fileOf($message));
        $this->messageService->assignPortalEmail($this->supplierId, $message, $detail['portal_waiting'][0]['id']);
        self::assertSame(['wrong.pdf', 'manual'], $this->fileOf($message));
    }

    public function testALaterKnownDeliveryTimeCorrectsAWrongGuessButNotTheOwner(): void
    {
        $guessed = $this->message('7700050', '2026-11-02 08:00:00');
        $this->email('2026-11-05 10:00:00', 'guess.pdf');
        $this->assign();
        self::assertSame(['guess.pdf', 'only_candidate'], $this->fileOf($guessed));

        $this->messages->updateState($guessed, 6, null, new \DateTimeImmutable('2026-11-09 08:00:00'));
        self::assertSame(0, $this->assign());
        self::assertSame([null, null], $this->fileOf($guessed), 'the files cannot precede the delivery');

        $email = $this->portalEmails->waitingFor($this->box['id'], '2026-11-02 08:00:00')[0];
        $this->messageService->assignPortalEmail($this->supplierId, $guessed, $email['id']);
        $this->assign();
        self::assertSame(['guess.pdf', 'manual'], $this->fileOf($guessed));
    }

    public function testOnlyAWaitingEmailOfTheSameBoxCanBeAssigned(): void
    {
        $otherBox = $this->connectEmailBox(Z::boxId('tstper'));
        $message = $this->message('7700060', '2026-11-02 08:00:00');
        $this->email('2026-11-05 10:00:00', 'foreign.pdf', $otherBox['id']);
        $foreign = $this->portalEmails->waitingFor($otherBox['id'], '2026-11-02 08:00:00')[0]['id'];

        foreach ([$foreign, 0, 999_999_999] as $emailId) {
            try {
                $this->messageService->assignPortalEmail($this->supplierId, $message, $emailId);
                self::fail('an e-mail of another box was assigned');
            } catch (DataboxException $e) {
                self::assertSame(404, $e->httpStatus);
            }
        }

        $this->email('2026-11-05 10:00:00', 'own.pdf');
        $this->assign();
        $this->email('2026-11-05 11:00:00', 'second.pdf');
        $second = $this->portalEmails->waitingFor($this->box['id'], '2026-11-02 08:00:00')[0]['id'];
        try {
            $this->messageService->assignPortalEmail($this->supplierId, $message, $second);
            self::fail('a message has one e-mail at most');
        } catch (DataboxException $e) {
            self::assertSame(409, $e->httpStatus);
        }
    }

    public function testTheFilesProveTheDeliveryAndTheMessageStopsCountingAsUndelivered(): void
    {
        $before = $this->messages->unreadSummary($this->supplierId);
        $id = $this->message('7700070', self::yesterdayMorning()->format('Y-m-d H:i:s'));
        self::assertSame($before['undelivered'] + 1, $this->messages->unreadSummary($this->supplierId)['undelivered']);
        $sentAt = self::yesterdayMorning()->modify('+10 minutes');
        $this->email($sentAt->format('Y-m-d H:i:s'), 'a.pdf');
        $this->assign();

        $summary = $this->messages->unreadSummary($this->supplierId);
        self::assertSame($before['undelivered'], $summary['undelivered']);
        self::assertSame($before['unread'] + 1, $summary['unread'], 'it is still news');
        $detail = $this->messageService->detail($this->supplierId, $id);
        self::assertSame('delivered_portal', $detail['state']);
        self::assertSame($sentAt->format('Y-m-d'), $detail['presumed_delivery_date']);
        self::assertSame(4, $detail['status'], 'the stored state is not touched');
        self::assertNull($detail['acceptance_time'], 'nor is the exact time made up');
        self::assertFalse($detail['open']['undelivered']);
        self::assertSame([['index' => 0, 'name' => 'a.pdf', 'size' => 14, 'mime' => null, 'meta_type' => null]], $detail['attachments']);
    }

    public function testTheSignedOriginalReplacesTheFilesFromThePortal(): void
    {
        $id = $this->message('7700080', '2026-11-02 08:00:00');
        $this->email('2026-11-05 10:00:00', 'from-portal.pdf');
        $this->assign();
        self::assertSame('bytes of from-portal.pdf', $this->messageService->attachment($this->supplierId, $id, 0)['bytes']);

        $this->messages->storeFile($id, 'zfo', Z::seal(Z::messageXml(['dm_id' => '7700080', 'sender' => F::SENDER_BOX, 'recipient' => F::RECIPIENT_BOX])));

        $detail = $this->messageService->detail($this->supplierId, $id);
        self::assertSame('zfo', $detail['attachments_source']);
        self::assertNull($detail['portal_match_basis']);
        self::assertNotContains('from-portal.pdf', array_column($detail['attachments'], 'name'));
        self::assertNotSame('bytes of from-portal.pdf', $this->messageService->attachment($this->supplierId, $id, 0)['bytes']);
    }

    public function testTheAccountantReadsTheFilesButDecidesNothing(): void
    {
        $this->boxes->update($this->box['id'], ['accountant_visible' => 1]);
        $id = $this->message('7700090', '2026-11-02 08:00:00');
        $this->email('2026-11-05 10:00:00', 'výměr.pdf');
        $waiting = $this->messageService->detail($this->supplierId, $id, true);
        self::assertSame([], $waiting['portal_waiting'], 'the choice is for the owner only');
        $this->assign();

        $activity = $this->createStub(ActivityLogger::class);
        $ip = $this->createStub(IpMatcher::class);
        $ip->method('clientIpFromRequest')->willReturn('127.0.0.1');
        $action = new DataboxMessageAction($activity, $ip, $this->messageService, $this->zfoImport, new DocumentStorage(Config::load(dirname(__DIR__, 4))));
        $request = fn (string $role, array $body = []) => (new ServerRequestFactory())->createServerRequest('GET', '/api/databox')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withParsedBody($body);
        $response = static fn () => (new ResponseFactory())->createResponse();

        $file = $action->attachment($request('accountant'), $response(), ['id' => $id, 'index' => 0]);
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('bytes of výměr.pdf', (string) $file->getBody());
        self::assertSame('application/octet-stream', $file->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('attachment; ', $file->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString(rawurlencode('výměr.pdf'), $file->getHeaderLine('Content-Disposition'));
        self::assertSame(404, $action->attachment($request('accountant'), $response(), ['id' => $id, 'index' => 1])->getStatusCode());

        self::assertSame(403, $action->unassignPortalEmail($request('accountant'), $response(), ['id' => $id])->getStatusCode());
        $unassigned = $action->unassignPortalEmail($request('admin'), $response(), ['id' => $id]);
        self::assertSame(200, $unassigned->getStatusCode());
        $emailId = json_decode((string) $unassigned->getBody(), true)['portal_waiting'][0]['id'];
        self::assertSame(403, $action->assignPortalEmail($request('accountant', ['email_id' => $emailId]), $response(), ['id' => $id])->getStatusCode());
        $assigned = $action->assignPortalEmail($request('admin', ['email_id' => $emailId]), $response(), ['id' => $id]);
        self::assertSame(200, $assigned->getStatusCode());
        self::assertSame('manual', json_decode((string) $assigned->getBody(), true)['portal_match_basis']);

        $this->boxes->update($this->box['id'], ['accountant_visible' => 0]);
        self::assertSame(404, $action->attachment($request('accountant'), $response(), ['id' => $id, 'index' => 0])->getStatusCode(), 'a closed box does not exist for the accountant');
    }
}
