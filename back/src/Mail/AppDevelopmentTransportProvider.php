<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Dev-only named project sandbox. No browser-controlled endpoint or credentials. */
final readonly class AppDevelopmentTransportProvider implements AppIndividualTransportProviderInterface
{
    public const IDS = ['mailpit', 'mailhog', 'smtp4dev', 'mailtrap'];

    public function __construct(private string $transport, private MailSender $sender)
    {
        if (!in_array($transport, self::IDS, true)) throw new \LogicException('Invalid development transport.');
    }

    public function id(): string { return $this->transport; }
    public function labelKey(): string { return 'individual_transport.'.$this->transport; }
    public function fields(): array { return []; }
    public function validate(#[\SensitiveParameter] array $parameters): void
    {
        if ($parameters !== []) throw new \InvalidArgumentException('invalid_individual_transport');
    }

    public function send(#[\SensitiveParameter] array $parameters, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void
    {
        $this->validate($parameters);
        $this->sender->send($mail, $recipient, $identity->email, $identity->name, $this->transport);
    }
}
