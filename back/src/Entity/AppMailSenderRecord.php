<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'symsvel_mails_app_senders')]
class AppMailSenderRecord
{
    #[ORM\Id]
    #[ORM\Column(name: 'owner_id', type: 'integer')]
    private int $ownerId;

    #[ORM\Column(length: 254, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 190, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(name: 'verified_at', length: 26, nullable: true)]
    private ?string $verifiedAt = null;

    #[ORM\Column(name: 'verification_token_hash', length: 64, nullable: true)]
    private ?string $verificationTokenHash = null;

    #[ORM\Column(name: 'verification_expires_at', length: 26, nullable: true)]
    private ?string $verificationExpiresAt = null;

    #[ORM\Column(length: 32)]
    private string $revision;

    public function __construct(int $ownerId)
    {
        $this->ownerId = AppMailOwner::id($ownerId);
        $this->revision = bin2hex(random_bytes(16));
    }
}
