<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailTransportRepository;

/** Self-service configuration and explicit selection. Does not perform delivery. */
final readonly class AppMailTransportPreferences
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailTransportRepository $repository,
        private AppMailIndividualSenderResolver $senders,
        private ?AppIndividualTransportCatalog $providers = null,
    ) {}

    public function read(#[\SensitiveParameter] string $bearer): array
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId): array {
            $summary = $this->repository->summary($ownerId);
            $selected = $this->repository->activeSenderRevision($ownerId);
            $tested = $this->repository->testedSenderRevision($ownerId);
            $qualified = false;
            if ($summary['configuration'] !== null && $tested !== null) {
                try {
                    if (isset($summary['configuration']['provider'])) {
                        $this->assertAvailable($this->repository->configuration($ownerId)['value']);
                    }
                    [$senderRevision] = $this->senders->resolve($ownerId);
                    $qualified = $tested === $senderRevision;
                } catch (MailTestSendException) {
                    // A stored test is not valid for an unavailable or unauthorized From.
                }
            }

            return [...$summary, 'qualified' => $qualified, 'selected' => $selected !== null,
                'active' => $qualified && $selected === $tested];
        }, true);
    }

    public function replace(#[\SensitiveParameter] string $bearer, ?string $revision, #[\SensitiveParameter] AppSmtpConfiguration|AppProviderConfiguration|null $value): void
    {
        $this->guard->writeForBearer($bearer, function (int $ownerId) use ($revision, $value): void {
            $this->assertAvailable($value);
            $this->repository->replace($ownerId, $revision, $value);
        }, true);
    }

    public function availableProviders(#[\SensitiveParameter] string $bearer, string $locale): array
    {
        return $this->guard->writeForBearer($bearer, fn () => $this->providers?->describe($locale) ?? [], true);
    }

    private function assertAvailable(#[\SensitiveParameter] AppSmtpConfiguration|AppProviderConfiguration|null $value): void
    {
        if ($value instanceof AppProviderConfiguration) {
            if ($this->providers === null) throw new MailTestSendException('individual_transport_unavailable', 409);
            $this->providers->requireProvider($value);
        }
    }

    public function select(#[\SensitiveParameter] string $bearer, string $revision, bool $active): string
    {
        return $this->guard->writeForBearer($bearer, function (int $ownerId) use ($revision, $active): string {
            // Deactivation must remain possible for an unreadable or stale configuration.
            if (!$active) {
                return $this->repository->select($ownerId, $revision, null);
            }
            try {
                $snapshot = $this->repository->configuration($ownerId);
            } catch (AppSmtpUnreadable) {
                throw new MailTestSendException('smtp_configuration_unreadable', 409);
            }
            if ($snapshot['revision'] !== $revision) {
                throw new MailRevisionConflict();
            }
            if ($snapshot['value'] === null) {
                throw new MailTestSendException('smtp_configuration_required', 409);
            }
            $this->assertAvailable($snapshot['value']);
            [$senderRevision] = $this->senders->resolve($ownerId);
            if ($this->repository->testedSenderRevision($ownerId) !== $senderRevision) {
                throw new MailTestSendException('smtp_test_required', 409);
            }
            return $this->repository->select($ownerId, $revision, $senderRevision);
        }, true);
    }
}
