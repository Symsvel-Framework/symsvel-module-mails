<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Internal bounded credentials envelope, never a public HTTP DTO. */
final readonly class AppProviderConfiguration
{
    /** @param array<string,string> $parameters */
    public function __construct(public string $provider, #[\SensitiveParameter] private array $parameters)
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,99}$/D', $provider) || in_array($provider, ['smtp', 'default'], true) || count($parameters) > 16) {
            throw new \InvalidArgumentException('invalid_individual_transport');
        }
        foreach ($parameters as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)
                || !is_string($value) || $value === '' || strlen($value) > 1024
                || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('invalid_individual_transport');
            }
        }
    }

    /** @return array<string,string> Internal access only. */
    public function parameters(): array { return $this->parameters; }

    public function __debugInfo(): array { return ['provider' => $this->provider, 'parameters' => '[redacted]']; }

    public function __serialize(): array { throw new \LogicException('Individual credentials cannot be serialized.'); }
}
