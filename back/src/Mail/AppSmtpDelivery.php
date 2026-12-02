<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Internal synchronous delivery primitive; no endpoint or automatic selection. */
final readonly class AppSmtpDelivery implements AppSmtpDeliveryInterface
{
    public function __construct(private AppSmtpDestinationResolver $destinations, private AppSmtpTransportFactory $factory) {}

    /** Caller must first authorize the owner, From, recipient and transport snapshot; never call under DB locks. */
    public function send(#[\SensitiveParameter] AppSmtpConfiguration $configuration, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void
    {
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid mail recipient.');
        }
        $message = (new Email())
            ->from(new Address($identity->email, $identity->name))
            ->to($recipient)
            ->subject($mail->subject)
            ->html($mail->html)
            ->text($mail->text);

        $destination = $this->destinations->resolve($configuration);
        $transport = $this->factory->create($configuration, $destination);
        try {
            // No shared transport, event dispatcher, debug logger or Messenger
            // envelope: Symfony's SMTP trace can contain authentication data.
            $transport->send($message);
        } catch (\Throwable) {
            // Remote SMTP messages and native traces may contain credentials.
            // Never chain the underlying exception or return its debug output.
            throw new AppSmtpNetworkException('smtp_delivery_failed');
        } finally {
            try {
                $transport->stop();
            } catch (\Throwable) {
                // QUIT failure must not turn an accepted message into a retry.
            }
            $transport->getStream()->getDebug();
        }
    }
}
