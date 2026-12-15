<?php

declare(strict_types=1);

namespace MyInvoice\Service\Databox\EmailNotice;

use MyInvoice\Service\Bank\EmailNotice\AuthMethod;
use MyInvoice\Service\Bank\EmailNotice\AuthVerdict;
use MyInvoice\Service\Bank\EmailNotice\Dkim\DkimMessage;
use MyInvoice\Service\Bank\EmailNotice\EmailAuthenticationVerifier;
use MyInvoice\Service\Bank\EmailNotice\EmailAuthResult;

/**
 * Decides whether a notification e-mail really comes from the data box system or from the citizen portal (Portál
 * občana). Not configurable: an e-mail is trusted only when
 *  - it is sent from the one address its sender uses: notifikace@ of the data box system (the older domain is kept for
 *    notices from before the move to datovka.gov.cz), or portalobcana@portal.gov.cz, and
 *  - its own DKIM signature verifies, was made by that same sender's domain and aligns with the From domain.
 *
 * Authentication-Results headers are deliberately not consulted: the mailbox provider may add none (Seznam), and a
 * header written by the sender proves nothing.
 */
final class DatovkaNoticeAuthenticator
{
    public const DOMAINS = ['datovka.gov.cz', 'mojedatovaschranka.cz'];
    private const LOCAL_PART = 'notifikace';
    /** The portal signs its e-mails since January 2025 only; older ones cannot be proven genuine. */
    private const PORTAL_DOMAINS = ['portal.gov.cz'];
    private const PORTAL_LOCAL_PART = 'portalobcana';

    public function __construct(private readonly EmailAuthenticationVerifier $verifier) {}

    /**
     * A notice of the data box system.
     *
     * @param string $sender the From header as the mailbox client decoded it
     * @param string $rawHeader header block exactly as received
     * @param string $rawBody undecoded body exactly as received
     */
    public function verify(string $sender, string $rawHeader, string $rawBody): EmailAuthResult
    {
        return $this->check($sender, $rawHeader, $rawBody, self::LOCAL_PART, self::DOMAINS, DkimMessage::MAX_BODY_BYTES);
    }

    /** An e-mail of the citizen portal, which carries the files of a data message. Same parameters as {@see verify()}. */
    public function verifyPortal(string $sender, string $rawHeader, string $rawBody): EmailAuthResult
    {
        return $this->check($sender, $rawHeader, $rawBody, self::PORTAL_LOCAL_PART, self::PORTAL_DOMAINS, PortalNoticeParser::MAX_BYTES);
    }

    /** The e-mail claims to come from the citizen portal (nothing is proven yet). */
    public function claimsPortal(string $sender): bool
    {
        return self::isFrom(self::address($sender), self::PORTAL_LOCAL_PART, self::PORTAL_DOMAINS);
    }

    /** @param list<string> $domains */
    private function check(string $sender, string $rawHeader, string $rawBody, string $localPart, array $domains, int $maxBodyBytes): EmailAuthResult
    {
        $fail = static fn (string $detail): EmailAuthResult => new EmailAuthResult(AuthVerdict::Fail, AuthMethod::DkimLocal, $detail);

        $address = self::address($sender);
        if ($address === null || !self::isFrom($address, $localPart, $domains)) {
            return $fail('sender_not_allowed');
        }

        // No Authentication-Results and no trusted server id: the message has to prove itself with its own signature.
        $result = $this->verifier->verify([], $address[1], null, $rawHeader, $rawBody, $maxBodyBytes);
        if (!$result->passed()) {
            return $result;
        }
        // The DKIM check accepts a signature of a parent or child of the From domain; here only the sender's own domains count.
        $signedBy = substr($result->detail, strlen('dkim_local_pass:'));
        return in_array($signedBy, $domains, true) ? $result : $fail('dkim_domain_not_allowed');
    }

    /**
     * @param array{0:string, 1:string}|null $address
     * @param list<string> $domains
     */
    private static function isFrom(?array $address, string $localPart, array $domains): bool
    {
        return $address !== null && $address[0] === $localPart && in_array($address[1], $domains, true);
    }

    /** @return array{0:string, 1:string}|null local part and domain (lower-case) of a From value ("Name" <a@b.cz> or a@b.cz), null when it has no single address */
    private static function address(string $sender): ?array
    {
        $sender = trim($sender);
        if (preg_match('/<([^<>\s]+)>\s*$/', $sender, $m) === 1) {
            $sender = $m[1];
        }
        return preg_match('/^([^\s<>",;@]+)@([^\s<>",;@]+)$/', strtolower($sender), $m) === 1 ? [$m[1], $m[2]] : null;
    }
}
