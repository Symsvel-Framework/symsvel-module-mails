<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Resolve immediately before use; no DNS cache or network I/O under account DB locks. */
final readonly class AppSmtpDestinationResolver
{
    public function __construct(private AppSmtpDnsResolver $dns, private AppSmtpDestinationPolicy $policy) {}

    public function resolve(#[\SensitiveParameter] AppSmtpConfiguration $configuration): AppSmtpDestination
    {
        // Reject unapproved names before any DNS traffic, including test sends.
        if (!$this->policy->allows($configuration)) {
            throw new AppSmtpNetworkException('smtp_destination_denied');
        }
        try {
            $addresses = $this->dns->addresses($configuration->host);
        } catch (AppSmtpNetworkException $e) {
            throw $e;
        } catch (\Exception) {
            throw new AppSmtpNetworkException('smtp_dns_failed');
        }
        if ($addresses === []) {
            throw new AppSmtpNetworkException('smtp_dns_failed');
        }

        return new AppSmtpDestination($configuration->host, $configuration->port, $addresses);
    }
}
