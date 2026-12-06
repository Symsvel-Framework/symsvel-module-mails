<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'symsvel_mails_app_transports')]
class AppMailTransportRecord
{
    #[ORM\Id]
    #[ORM\Column(name: 'owner_id', type: 'integer')]
    private int $ownerId;

    #[ORM\Column(type: 'text')]
    private string $configuration;

    #[ORM\Column(length: 32)]
    private string $revision;

    #[ORM\Column(name: 'tested_sender_revision', length: 32, nullable: true)]
    private ?string $testedSenderRevision = null;

    #[ORM\Column(name: 'active_sender_revision', length: 32, nullable: true)]
    private ?string $activeSenderRevision = null;

    public function __construct(int $ownerId, string $encryptedConfiguration)
    {
        $this->ownerId = AppMailOwner::id($ownerId);
        $this->configuration = $encryptedConfiguration;
        $this->revision = bin2hex(random_bytes(16));
    }
}
