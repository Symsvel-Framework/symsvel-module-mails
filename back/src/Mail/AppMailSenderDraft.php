<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Stored preferences only. An address here is never proof of ownership or authorization. */
final readonly class AppMailSenderDraft
{
    public function __construct(public ?string $email = null, public ?string $name = null)
    {
        if ($email !== null && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new \InvalidArgumentException('Invalid App mail sender address.');
        }
        if ($name !== null && (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 190
            || preg_match('/[\x00-\x1f\x7f]/', $name))) {
            throw new \InvalidArgumentException('Invalid App mail sender name.');
        }
    }

    public function isEmpty(): bool
    {
        return $this->email === null && $this->name === null;
    }
}
