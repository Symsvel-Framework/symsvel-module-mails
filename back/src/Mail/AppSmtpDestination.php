<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** One authorized resolution snapshot. Never use host for a second socket lookup. */
final readonly class AppSmtpDestination
{
    /** @var non-empty-list<string> */
    public array $addresses;

    /** @param list<string> $addresses */
    public function __construct(public string $host, public int $port, array $addresses)
    {
        if ($addresses === [] || count($addresses) > 64 || !in_array($port, [465, 587], true)) {
            throw new AppSmtpNetworkException('smtp_destination_denied');
        }
        $unique = [];
        foreach ($addresses as $address) {
            if (!is_string($address) || !AppSmtpPublicAddress::allows($address)) {
                throw new AppSmtpNetworkException('smtp_destination_denied');
            }
            $canonical = inet_ntop(inet_pton($address));
            $unique[$canonical] = $canonical;
        }
        $this->addresses = array_values($unique);
    }

    /** Literal socket target; TLS must separately verify the original host. */
    public function socketAddress(): string
    {
        $address = $this->addresses[0];

        return (str_contains($address, ':') ? '['.$address.']' : $address).':'.$this->port;
    }
}
