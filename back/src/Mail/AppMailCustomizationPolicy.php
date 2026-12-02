<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Effective capabilities from a current, trusted platform settings snapshot. */
final readonly class AppMailCustomizationPolicy
{
    public const CUSTOMIZATION_KEY = 'mails.app_customization_enabled';
    public const TRANSPORT_KEY = 'mails.app_custom_transport_enabled';
    public const KEYS = [self::CUSTOMIZATION_KEY, self::TRANSPORT_KEY];

    public bool $customizationEnabled;
    public bool $customTransportEnabled;

    /** @param array<string, ?string> $values */
    public function __construct(array $values)
    {
        $this->customizationEnabled = ($values[self::CUSTOMIZATION_KEY] ?? null) === '1';
        $this->customTransportEnabled = $this->customizationEnabled
            && ($values[self::TRANSPORT_KEY] ?? null) === '1';
    }
}
