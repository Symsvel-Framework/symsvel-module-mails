<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Syntax only. Network admission, DNS pinning and TLS verification are separate requirements. */
final readonly class AppSmtpConfiguration
{
    public string $host;

    public function __construct(
        string $host,
        public int $port,
        public string $username,
        #[\SensitiveParameter] private string $password,
    ) {
        $host = strtolower($host);
        if (!self::validHost($host)
            || !in_array($port, [465, 587], true)
            || $username === '' || $username === '0' || strlen($username) > 320 || !mb_check_encoding($username, 'UTF-8')
            || $password === '' || strlen($password) > 1024 || !mb_check_encoding($password, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $username.$password)) {
            throw new \InvalidArgumentException('invalid_smtp_configuration');
        }
        $this->host = $host;
    }

    /** Shared DNS-name syntax for configuration and deployment endpoint policy. */
    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253 && str_contains($host, '.') && !str_ends_with($host, '.')
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match('/[a-z]/D', substr($host, strrpos($host, '.') + 1)) === 1
            && preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid|example|onion|home|lan|arpa)$/D', $host) === 0;
    }

    /** Explicit internal access only; never serialize the object as an HTTP DTO. */
    public function password(): string
    {
        return $this->password;
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'username' => '[redacted]', 'password' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('SMTP credentials cannot be serialized.');
    }
}
