<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

interface ImapMailboxClientInterface
{
    /**
     * @param array<string,mixed> $settings Settings including decrypted password.
     * @return list<BankEmailNoticeMessage>
     */
    public function latest(array $settings, int $limit): array;

    /**
     * Like {@see latest()} for a folder whose e-mails carry attachments: reads the headers and downloads only the bodies the
     * caller asks for, so that e-mails it already knows are not transferred again. `raw` is empty for an e-mail whose body was
     * not wanted or is larger than $maxBytes; `text` is always empty. One call downloads at most $maxBytes of bodies, the
     * oldest first; an e-mail that would exceed it is left out and comes with the next call.
     *
     * @param array<string,mixed> $settings Settings including decrypted password.
     * @param \Closure(?string $messageId): bool $wantsBody gets the Message-ID, null when the e-mail has none
     * @return list<BankEmailNoticeMessage> newest first
     */
    public function latestWithBodies(array $settings, int $limit, \Closure $wantsBody, int $maxBytes): array;

    /**
     * @param array<string,mixed> $settings Settings including decrypted password.
     * @return array{ok:bool,message:string,folders?:list<string>}
     */
    public function test(array $settings): array;

    /**
     * @param array<string,mixed> $settings Settings including decrypted password.
     * @param 'success'|'failure' $kind
     */
    public function postProcess(array $settings, BankEmailNoticeMessage $message, string $kind): ?string;
}
