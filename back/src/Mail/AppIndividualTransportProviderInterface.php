<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Opt-in module contract. Validation is local and side-effect free.
 * Delivery must use a fixed, provider-owned endpoint, never a user URL or DSN.
 * Do not log, serialize, queue or retain credentials or remote diagnostic bodies.
 */
interface AppIndividualTransportProviderInterface
{
    public function id(): string;

    /** Translation key in the native mails domain, FR and EN. */
    public function labelKey(): string;

    /** @return array<string, array{label: string, type: 'text'|'password'}> All fields required; values are write-only. */
    public function fields(): array;

    /** @param array<string,string> $parameters Throw InvalidArgumentException for invalid values. */
    public function validate(#[\SensitiveParameter] array $parameters): void;

    /** Outside the owner transaction; immutable admitted credentials. */
    public function send(#[\SensitiveParameter] array $parameters, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void;
}
