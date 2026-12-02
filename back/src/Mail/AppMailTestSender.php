<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Synthetic self-test only. Never accepts an address, transport or real business variables from HTTP. */
final readonly class AppMailTestSender
{
    public function __construct(
        private AppMailWriteGuard $guard,
        private AppMailPlatformSenderResolver $senderResolver,
        private MailSender $sender,
        private RateLimiterFactory $accountLimiter,
        private RateLimiterFactory $platformLimiter,
        private TranslatorInterface $translator,
        private ?AppVerifiedMailbox $mailbox = null,
    ) {}

    /** @param callable(int): RenderedMail $render */
    public function send(#[\SensitiveParameter] string $bearer, string $locale, callable $render): void
    {
        [$recipient, $identity, $mail] = $this->guard->writeForBearer($bearer, function (int $ownerId) use ($render, $locale): array {
            $recipient = $this->mailbox?->verifiedAddress($ownerId);
            if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
                || str_ends_with(strtolower($recipient), '@example.invalid')) {
                throw new MailTestSendException('test_recipient_unavailable', 409);
            }
            try {
                $identity = $this->senderResolver->resolve($ownerId);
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

        // Release all DB locks before handing off to Symfony Mailer. Use exactly
        // the named transport and From authorized in the snapshot, not mutable Settings.
        try {
            $this->sender->send($mail, $recipient, $identity->identity->email, $identity->identity->name, $identity->transport);
        } catch (TransportExceptionInterface) {
            throw new MailTestSendException('test_transport_failed', 503);
        } catch (\LogicException) {
            throw new MailTestSendException('test_configuration_invalid', 409);
        }
    }
}
