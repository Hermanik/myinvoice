<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

/** Outcome of reading one e-mail of the citizen portal: the notice, or the reason there is none. */
final readonly class PortalNoticeParse
{
    /**
     * @param string $reason stable code, never part of the e-mail; '' with a notice
     * @param bool $unreadable a data message notice the application failed to read, as opposed to an e-mail about something else
     */
    private function __construct(
        public ?PortalNotice $notice,
        public string $reason = '',
        public bool $unreadable = false,
    ) {}

    public static function notice(PortalNotice $notice): self
    {
        return new self($notice);
    }

    public static function ignored(string $reason): self
    {
        return new self(null, $reason);
    }

    public static function failed(string $reason): self
    {
        return new self(null, $reason, true);
    }
}
