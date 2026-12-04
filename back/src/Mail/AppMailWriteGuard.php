<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Settings\Service\SettingManager;

/** Internal transaction boundary; the owner ID must come from native App authentication. */
final readonly class AppMailWriteGuard
{
    private ?AppMailAccountLock $account;

    /** @param iterable<AppMailAccountLock> $accounts */
    public function __construct(
        private Connection $connection,
        private SettingManager $settings,
        iterable $accounts,
        private AppMailTemplateCatalog $catalog,
    ) {
        $account = null;
        foreach ($accounts as $candidate) {
            if (!$candidate instanceof AppMailAccountLock || $account !== null) {
                throw new \LogicException('Invalid or duplicate App mail account lock.');
            }
            $account = $candidate;
        }
        $this->account = $account;
    }

    /**
     * Self-service entry point. Resolve the owner from the native App Bearer,
     * then recheck the same identity inside the protected transaction.
     * The callback receives the resolved owner, never an externally chosen ID.
     *
     * @template T
     * @param callable(int, AppMailCustomizationPolicy): T $operation
     * @return T
     */
    public function writeForBearer(#[\SensitiveParameter] string $rawBearer, callable $operation, bool $requiresCustomTransport = false, bool $allowTransportOnly = false): mixed
    {
        if (!$this->account instanceof AppMailBearerIdentity) {
            throw new AppMailAccessDenied('app_account_unavailable');
        }
        $ownerId = $this->account->resolve($rawBearer);
        if ($ownerId === null || $ownerId < 1) {
            throw new AppMailAccessDenied('app_account_unavailable');
        }
        return $this->write($ownerId, function (AppMailCustomizationPolicy $policy) use ($rawBearer, $ownerId, $operation): mixed {
            if ($this->account->resolve($rawBearer) !== $ownerId) {
                throw new AppMailAccessDenied('app_account_unavailable');
            }
            return $operation($ownerId, $policy);
        }, $requiresCustomTransport, $allowTransportOnly);
    }

    /**
     * Account first, Settings second: matches the native GDPR owner transaction.
     * The callback performs database-only work on the same connection. It must
     * propagate any persistence exception, never send a mail or perform I/O.
     *
     * @template T
     * @param callable(AppMailCustomizationPolicy): T $operation
     * @return T
     */
    public function write(int $ownerId, callable $operation, bool $requiresCustomTransport = false, bool $allowTransportOnly = false): mixed
    {
        if ($ownerId < 1 || $this->account === null) {
            throw new AppMailAccessDenied('app_account_unavailable');
        }
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('App mail guard owns the transaction.');
        }

        return $this->connection->transactional(function () use ($ownerId, $operation, $requiresCustomTransport, $allowTransportOnly): mixed {
            if (!$this->account->lockActive($ownerId)) {
                throw new AppMailAccessDenied('app_account_unavailable');
            }
            $policy = new AppMailCustomizationPolicy($this->settings->currentValues(AppMailCustomizationPolicy::KEYS, true));
            if (!$policy->customizationEnabled) {
                throw new AppMailAccessDenied('app_customization_disabled');
            }
            if ($requiresCustomTransport && !$policy->customTransportEnabled) {
                throw new AppMailAccessDenied('app_custom_transport_disabled');
            }

            // Only explicitly transport-related operations may run without
            // an eligible business template. Contextual sends and content
            // operations retain the original catalogue authorization.
            $transportAccess = $policy->customTransportEnabled && ($requiresCustomTransport || $allowTransportOnly);
            if (!$transportAccess && $this->catalog->forOwner($ownerId) === []) {
                throw new AppMailAccessDenied('app_mail_owner_ineligible');
            }

            return $operation($policy);
        });
    }
}
