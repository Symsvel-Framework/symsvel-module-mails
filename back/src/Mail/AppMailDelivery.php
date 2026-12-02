<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/** Dispatch exactly the admitted snapshot, outside the DB transaction. */
final readonly class AppMailDelivery
{
    public function __construct(private MailSender $platform, private AppSmtpDeliveryInterface $individual) {}

    public function send(RenderedMail $mail, string $recipient, #[\SensitiveParameter] AppMailPlatformSender|AppMailIndividualSender $sender): void
    {
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid mail recipient.');
        }
        if ($sender instanceof AppMailIndividualSender) {
            $this->individual->send($sender->configuration, $mail, $recipient, $sender->identity);
            return;
        }
        try {
            $this->platform->send($mail, $recipient, $sender->identity->email, $sender->identity->name, $sender->transport);
        } catch (TransportExceptionInterface) {
            throw new MailTestSendException('test_transport_failed', 503);
        } catch (\LogicException) {
            throw new MailTestSendException('test_configuration_invalid', 409);
        }
    }
}
