<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

/** One e-mail of the citizen portal (Portál občana): the files of a delivered data message and the box it arrived in. */
final readonly class PortalNotice
{
    /**
     * @param \DateTimeImmutable $sentAt signed Date header: when the portal created the e-mail, i.e. after the delivery
     * @param list<array{name:string, bytes:string}> $files
     * @param string $contentHash SHA-256 of the signed date and body: the same for a copy sent under another Message-ID
     */
    public function __construct(
        public string $boxId,
        public \DateTimeImmutable $sentAt,
        public array $files,
        public string $contentHash,
    ) {}
}
