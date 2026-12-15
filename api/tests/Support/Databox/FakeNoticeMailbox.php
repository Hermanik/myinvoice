<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support\Databox;

use MyInvoice\Service\Bank\EmailNotice\BankEmailNoticeMessage;
use MyInvoice\Service\Bank\EmailNotice\ImapMailboxClientInterface;

/** An IMAP mailbox that hands out the messages it was given and remembers how it was read. */
final class FakeNoticeMailbox implements ImapMailboxClientInterface
{
    /** @var list<BankEmailNoticeMessage> */
    public array $messages = [];
    /** @var list<array{settings:array<string,mixed>, limit:int}> */
    public array $reads = [];
    /** @var list<?string> Message-IDs of the e-mails whose body was downloaded */
    public array $bodies = [];
    public int $postProcessed = 0;
    public ?\Throwable $failWith = null;

    /** @param list<string> $raws complete raw messages, newest first like a real mailbox lists them */
    public function fill(array $raws): void
    {
        $this->messages = array_map(static fn (string $raw, int $i): BankEmailNoticeMessage => DatovkaNoticeFixtures::message($raw, $i + 1), $raws, array_keys($raws));
    }

    public function latest(array $settings, int $limit): array
    {
        throw new \LogicException('The data box watcher must not download every body again and again.');
    }

    public function latestWithBodies(array $settings, int $limit, \Closure $wantsBody, int $maxBytes): array
    {
        $this->reads[] = ['settings' => $settings, 'limit' => $limit];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        return array_map(function (BankEmailNoticeMessage $m) use ($wantsBody, $maxBytes): BankEmailNoticeMessage {
            if ($wantsBody($m->messageId) && strlen($m->raw) <= $maxBytes) {
                $this->bodies[] = $m->messageId;
                return $m;
            }
            return new BankEmailNoticeMessage($m->uid, $m->messageId, $m->date, $m->sender, $m->subject, '', '', rawHeader: $m->rawHeader);
        }, $this->messages);
    }

    public function test(array $settings): array
    {
        return ['ok' => true, 'message' => 'ok'];
    }

    public function postProcess(array $settings, BankEmailNoticeMessage $message, string $kind): ?string
    {
        $this->postProcessed++;
        return null;
    }
}
