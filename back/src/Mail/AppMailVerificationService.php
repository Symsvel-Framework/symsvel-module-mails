<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Mails\Repository\AppMailSenderVerification;

/** Native system message, never rendered through a tenant-editable template. */
final readonly class AppMailVerificationService
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailPreferencesRepository $preferences,
        private AppMailSenderVerification $verification,
        private AppMailSenderProof $proof,
        private RateLimiterFactory $accountLimiter,
        private RateLimiterFactory $addressLimiter,
        private RateLimiterFactory $platformLimiter,
        private ConfiguredMailSender $sender,
        private TranslatorInterface $translator,
    ) {}

    /**
     * The browser never supplies a recipient and never receives the raw code.
     * The committed challenge is delivered only after releasing DB locks.
     * @return 'already_verified'|'accepted'
     */
    public function request(#[\SensitiveParameter] string $bearer, string $revision, string $locale): string
    {
        $challenge = $this->guard->writeForBearer($bearer, function (int $ownerId) use ($revision): ?AppMailSenderChallenge {
            $snapshot = $this->preferences->sender($ownerId);
            if ($snapshot['revision'] !== $revision) {
                throw new MailRevisionConflict();
            }
            $email = $snapshot['value']?->email;
            if ($email === null || str_ends_with(strtolower($email), '@example.invalid')) {
                throw new AppMailVerificationException('sender_address_required', 409);
            }
            if ($this->proof->isVerified($ownerId, $email)) {
                return null;
            }
            // No rollback of consumed quotas on a failed delivery or DB write.
            if (!$this->accountLimiter->create('owner:'.$ownerId)->consume(1)->isAccepted()
                || !$this->addressLimiter->create('address:'.hash('sha256', strtolower($email)))->consume(1)->isAccepted()
                || !$this->platformLimiter->create('platform')->consume(1)->isAccepted()) {
                throw new AppMailVerificationException('sender_verification_rate_limited', 429);
            }
            return $this->verification->issue($ownerId, $revision, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        }, allowTransportOnly: true);
        if ($challenge === null) {
            return 'already_verified';
        }

        $language = str_starts_with(strtolower($locale), 'fr') ? 'fr' : 'en';
        $subject = $this->translator->trans('sender_verification.subject', [], 'mails', $language);
        $intro = $this->translator->trans('sender_verification.intro', [], 'mails', $language);
        $expiry = $this->translator->trans('sender_verification.expiry', [], 'mails', $language);
        $ignore = $this->translator->trans('sender_verification.ignore', [], 'mails', $language);
        $text = implode("\n\n", [$intro, $challenge->raw, $expiry, $ignore]);
        $html = implode('', array_map(
            static fn (string $part): string => '<p>'.htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>',
            [$intro, $challenge->raw, $expiry, $ignore],
        ));

        try {
            $this->sender->send(new RenderedMail($subject, $html, $text), $challenge->email);
        } catch (TransportExceptionInterface) {
            throw new AppMailVerificationException('sender_verification_delivery_failed', 503);
        } catch (\LogicException) {
            throw new AppMailVerificationException('sender_verification_configuration_invalid', 409);
        }
        return 'accepted';
    }

    /** The one-time secret is accepted only from the same authenticated account. */
    public function confirm(#[\SensitiveParameter] string $bearer, #[\SensitiveParameter] string $code): bool
    {
        return $this->guard->writeForBearer($bearer, fn (int $ownerId): bool =>
            $this->verification->consume($ownerId, $code, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))), allowTransportOnly: true);
    }
}
