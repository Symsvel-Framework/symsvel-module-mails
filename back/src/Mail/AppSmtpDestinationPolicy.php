<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Deployment-owned exact SMTP endpoints. An empty or malformed list denies all. */
final readonly class AppSmtpDestinationPolicy
{
    /** @var array<string, true> */
    private array $allowed;

    public function __construct(string $rules = '')
    {
        $allowed = [];
        if (trim($rules) !== '' && strlen($rules) <= 8192) {
            foreach (explode(',', $rules) as $entry) {
                if (!preg_match('/^([a-zA-Z0-9.-]+):(465|587)$/D', trim($entry), $match)) {
                    $allowed = [];
                    break;
                }
                $host = strtolower($match[1]);
                if (!AppSmtpConfiguration::validHost($host)) {
                    $allowed = [];
                    break;
                }
                $allowed[$host.':'.$match[2]] = true;
            }
        }
        $this->allowed = $allowed;
    }

    public function allows(#[\SensitiveParameter] AppSmtpConfiguration $configuration): bool
    {
        return isset($this->allowed[$configuration->host.':'.$configuration->port]);
    }
}
