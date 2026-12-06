<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Synthetic self-test only. Never accepts an address, transport or real business variables from HTTP. */
final readonly class AppMailTestSender
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailDeliveryResolver $senderResolver,
        private AppMailDelivery $sender,
        private RateLimiterFactory $accountLimiter,
        private RateLimiterFactory $platformLimiter,
        private TranslatorInterface $translator,
        private ?AppVerifiedMailbox $mailbox = null,
    ) {}

    /** @param callable(int): RenderedMail $render */
    public function send(#[\SensitiveParameter] string $bearer, string $locale, callable $render): void
    {
        [$recipient, $identity, $mail] = $this->guard->writeForBearer($bearer, function (int $ownerId, AppMailCustomizationPolicy $policy) use ($render, $locale): array {
            $recipient = $this->mailbox?->verifiedAddress($ownerId);
            if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
                || str_ends_with(strtolower($recipient), '@example.invalid')) {
                throw new MailTestSendException('test_recipient_unavailable', 409);
            }
            try {
                $identity = $this->senderResolver->resolve($ownerId, $policy);
            } catch (\InvalidArgumentException) {
                throw new MailTestSendException('test_configuration_invalid', 409);
            }
            $draft = $render($ownerId);
            if (!$this->accountLimiter->create('app:'.$ownerId)->consume(1)->isAccepted()
                || !$this->platformLimiter->create('platform')->consume(1)->isAccepted()) {
                throw new MailTestSendException('test_rate_limited', 429);
            }
            $subject = $this->translator->trans('test.subject', ['%subject%' => $draft->subject], 'mails', str_starts_with($locale, 'fr') ? 'fr' : 'en');

            return [$recipient, $identity, new RenderedMail($subject, $draft->html, $draft->text)];
        });

        // Use the exact admitted transport after releasing every DB lock.
        $this->sender->send($mail, $recipient, $identity);
    }
}
