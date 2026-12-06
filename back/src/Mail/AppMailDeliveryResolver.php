<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailTransportRepository;

/** Resolve under the native owner/settings transaction; no DNS or SMTP here. */
final readonly class AppMailDeliveryResolver
{
    public function __construct(
        private AppMailPlatformSenderResolver $platform,
        private AppMailIndividualSenderResolver $individual,
        private AppMailTransportRepository $transports,
        private ?AppIndividualTransportCatalog $providers = null,
    ) {}

    public function resolve(int $ownerId, AppMailCustomizationPolicy $policy): AppMailPlatformSender|AppMailIndividualSender
    {
        if (!$policy->customizationEnabled) {
            throw new AppMailAccessDenied('app_customization_disabled');
        }
        // BO policy takes precedence. An explicitly forbidden individual
        // transport cannot be read, decrypted or contacted.
        if (!$policy->customTransportEnabled) {
            return $this->platform->resolve($ownerId);
        }
        $selected = $this->transports->activeSenderRevision($ownerId);
        if ($selected === null) {
            return $this->platform->resolve($ownerId);
        }
        try {
            $snapshot = $this->transports->configuration($ownerId);
        } catch (AppSmtpUnreadable) {
            throw new MailTestSendException('smtp_configuration_unreadable', 409);
        }
        [$senderRevision, $identity] = $this->individual->resolve($ownerId);
        if ($snapshot['value'] === null || $selected !== $senderRevision
            || $this->transports->testedSenderRevision($ownerId) !== $senderRevision) {
            throw new MailTestSendException('smtp_test_required', 409);
        }

        if ($snapshot['value'] instanceof AppProviderConfiguration) {
            if ($this->providers === null) throw new MailTestSendException('individual_transport_unavailable', 409);
            $this->providers->requireProvider($snapshot['value']);
        }
        return new AppMailIndividualSender($identity, $snapshot['value']);
    }
}
