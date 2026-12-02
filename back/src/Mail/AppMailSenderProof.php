<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailSenderVerification;

/** Current mailbox possession only. No transport authority is granted here. */
final readonly class AppMailSenderProof
{
    public function __construct(
        private AppMailSenderVerification $verification,
        private ?AppVerifiedMailbox $mailbox = null,
    ) {}

    public function isVerified(int $ownerId, string $email): bool
    {
        if ($ownerId < 1 || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || str_ends_with(strtolower($email), '@example.invalid')) {
            return false;
        }
        // Exact comparison avoids conflating case-sensitive local parts. A
        // different spelling can still be confirmed by an explicit challenge.
        return $this->mailbox?->verifiedAddress($ownerId) === $email
            || $this->verification->isVerified($ownerId, $email);
    }
}
