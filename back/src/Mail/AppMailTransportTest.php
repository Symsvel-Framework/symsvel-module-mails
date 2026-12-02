<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Mails\Repository\AppMailTransportRepository;
use SymSvel\Module\Settings\Service\SettingManager;

/** Qualifies a saved revision only. Never activates the transport. */
final readonly class AppMailTransportTest
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailTransportRepository $transports,
        private AppMailPreferencesRepository $preferences,
        private AppMailSenderProof $proof,
        private SettingManager $settings,
        private AppSmtpDeliveryInterface $delivery,
        private RateLimiterFactory $accountLimiter,
        private RateLimiterFactory $platformLimiter,
        private TranslatorInterface $translator,
        private ?AppVerifiedMailbox $mailbox = null,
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
        $subject = $this->translator->trans('smtp_test.subject', [], 'mails', $language);
        $text = $this->translator->trans('smtp_test.body', [], 'mails', $language);
        $mail = new RenderedMail($subject, '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>', $text);
        // DNS and SMTP happen outside the account transaction.
        $this->delivery->send($config, $mail, $recipient, $identity);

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
        $sender = $this->preferences->sender($ownerId);
        $email = $sender['value']?->email;
        $global = $this->settings->currentValues(['mails.sender_email'], true)['mails.sender_email'] ?? '';
        if ($email === null || $sender['revision'] === null || strcasecmp($email, $global) === 0
            || !$this->proof->isVerified($ownerId, $email)) {
            throw new MailTestSendException('sender_not_authorized', 409);
        }
        $recipient = $this->mailbox?->verifiedAddress($ownerId);
        if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
            || str_ends_with(strtolower($recipient), '@example.invalid')) {
            throw new MailTestSendException('test_recipient_unavailable', 409);
        }

        return [$transport['value'], $sender['revision'], new MailSenderIdentity($email, $sender['value']->name ?? ''), $recipient];
    }
}
