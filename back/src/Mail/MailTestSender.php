<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Sends a synthetic draft only to its authenticated, verified BO owner. */
final readonly class MailTestSender
{
    private ?MailTestRecipientProviderInterface $recipientProvider;

    /** @param iterable<MailTestRecipientProviderInterface> $providers */
    public function __construct(
        iterable $providers,
        private RateLimiterFactory $limiter,
        private ConfiguredMailSender $sender,
        private TranslatorInterface $translator,
    ) {
        $owner = null;
        foreach ($providers as $provider) {
            if (!$provider instanceof MailTestRecipientProviderInterface || $owner !== null) {
                throw new \LogicException('Exactly one BO test recipient provider is supported.');
            }
            $owner = $provider;
        }
        $this->recipientProvider = $owner;
    }

    public function available(): bool
    {
        return $this->recipientProvider !== null;
    }

    public function send(int $actorId, string $locale, RenderedMail $draft): void
    {
        $recipient = $actorId > 0 ? $this->recipientProvider?->verifiedAddress($actorId) : null;
        if ($recipient === null || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new MailTestSendException('test_recipient_unavailable', 409);
        }
        // A failed transport attempt also consumes quota; never retry implicitly.
        if (!$this->limiter->create('bo:'.$actorId)->consume(1)->isAccepted()) {
            throw new MailTestSendException('test_rate_limited', 429);
        }
        $sampleLocale = str_starts_with($locale, 'fr') ? 'fr' : 'en';
        $subject = $this->translator->trans('test.subject', ['%subject%' => $draft->subject], 'mails', $sampleLocale);
        try {
            $this->sender->send(new RenderedMail($subject, $draft->html, $draft->text), $recipient);
        } catch (TransportExceptionInterface) {
            throw new MailTestSendException('test_transport_failed', 503);
        } catch (\LogicException) {
            throw new MailTestSendException('test_configuration_invalid', 409);
        }
    }
}
