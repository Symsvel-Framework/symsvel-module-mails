<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Uses the host's configured DNS resolver, never an address supplied by HTTP. */
final class NativeAppSmtpDnsResolver implements AppSmtpDnsResolver
{
    public function addresses(string $host): array
    {
        $addresses = [];
        // Absolute DNS name avoids local search suffixes. A recursive resolver
        // follows aliases; inspect all address records in each answer.
        foreach ([DNS_A, DNS_AAAA] as $family) {
            $records = @dns_get_record($host.'.', $family);
            if ($records === false) {
                throw new AppSmtpNetworkException('smtp_dns_failed');
            }
            foreach ($records as $record) {
                if (($record['type'] ?? null) === 'A') {
                    $address = $record['ip'] ?? null;
                } elseif (($record['type'] ?? null) === 'AAAA') {
                    $address = $record['ipv6'] ?? null;
                } else {
                    continue;
                }
                if (!is_string($address)) {
                    throw new AppSmtpNetworkException('smtp_dns_failed');
                }
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
