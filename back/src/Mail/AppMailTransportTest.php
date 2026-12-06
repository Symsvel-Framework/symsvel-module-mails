<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\Mails\Repository\AppMailTransportRepository;

/** Qualifies a saved revision only. Never activates the transport. */
final readonly class AppMailTransportTest
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailTransportRepository $transports,
        private AppMailIndividualSenderResolver $senders,
        private AppSmtpDeliveryInterface $delivery,
        private RateLimiterFactory $accountLimiter,
        private RateLimiterFactory $platformLimiter,
        private TranslatorInterface $translator,
        private ?AppVerifiedMailbox $mailbox = null,
        private ?AppIndividualTransportCatalog $providers = null,
    ) {}

    public function test(#[\SensitiveParameter] string $bearer, string $revision, string $locale): string
    {
        [$owner, $config, $senderRevision, $identity, $recipient] = $this->guard->writeForBearer($bearer,
            function (int $ownerId) use ($revision): array {
                [$config, $senderRevision, $identity, $recipient] = $this->snapshot($ownerId, $revision);
                // Share the existing App test-send budget; failed attempts consume quota.
                if (!$this->accountLimiter->create('app:'.$ownerId)->consume(1)->isAccepted()
                    || !$this->platformLimiter->create('platform')->consume(1)->isAccepted()) {
                    throw new MailTestSendException('test_rate_limited', 429);
                }
                return [$ownerId, $config, $senderRevision, $identity, $recipient];
            }, true);

        $language = $locale === 'fr' ? 'fr' : 'en';
        $prefix = $config instanceof AppProviderConfiguration ? 'individual_test' : 'smtp_test';
        $subject = $this->translator->trans($prefix.'.subject', [], 'mails', $language);
        $text = $this->translator->trans($prefix.'.body', [], 'mails', $language);
        $mail = new RenderedMail($subject, '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>', $text);
        // DNS and SMTP happen outside the account transaction.
        if ($config instanceof AppProviderConfiguration) {
            if ($this->providers === null) throw new MailTestSendException('individual_transport_unavailable', 409);
            $this->providers->send($config, $mail, $recipient, $identity);
        } else {
            $this->delivery->send($config, $mail, $recipient, $identity);
        }

        return $this->guard->writeForBearer($bearer, function (int $ownerId) use ($owner, $revision, $senderRevision, $identity, $recipient): string {
            if ($ownerId !== $owner) {
                throw new AppMailAccessDenied('app_account_unavailable');
            }
            [, $currentSenderRevision, $currentIdentity, $currentRecipient] = $this->snapshot($ownerId, $revision);
            if ($currentSenderRevision !== $senderRevision || $currentIdentity != $identity || $currentRecipient !== $recipient) {
                throw new MailRevisionConflict();
            }
            return $this->transports->recordTest($ownerId, $revision, $senderRevision);
        }, true);
    }

    private function snapshot(int $ownerId, string $revision): array
    {
        try {
            $transport = $this->transports->configuration($ownerId);
        } catch (AppSmtpUnreadable) {
            throw new MailTestSendException('smtp_configuration_unreadable', 409);
        }
        if ($transport['revision'] !== $revision) {
            throw new MailRevisionConflict();
        }
        if ($transport['value'] === null) {
            throw new MailTestSendException('smtp_configuration_required', 409);
        }
        if ($transport['value'] instanceof AppProviderConfiguration) {
            if ($this->providers === null) throw new MailTestSendException('individual_transport_unavailable', 409);
            $this->providers->requireProvider($transport['value']);
        }
        [$senderRevision, $identity] = $this->senders->resolve($ownerId);
        $recipient = $this->mailbox?->verifiedAddress($ownerId);
        if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
            || str_ends_with(strtolower($recipient), '@example.invalid')) {
            throw new MailTestSendException('test_recipient_unavailable', 409);
        }

        return [$transport['value'], $senderRevision, $identity, $recipient];
    }
}
