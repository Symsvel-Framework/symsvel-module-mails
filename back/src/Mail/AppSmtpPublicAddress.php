<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Conservative public-unicast policy, not a substitute for an egress firewall. */
final class AppSmtpPublicAddress
{
    public static function allows(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = inet_pton($address);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 4) {
            // Deny entire special-purpose blocks, including globally reachable
            // exceptions, shared space, benchmarks, multicast and reserved space.
            foreach (['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
                '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
                '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'] as $range) {
                if (self::inRange($bytes, $range)) {
                    return false;
                }
            }

            return true;
        }

        // Only ordinary IPv6 global unicast. Reject mapped/compatible IPv4,
        // NAT64, ULA, link-local, multicast, Teredo, 6to4 and documentation.
        if (!self::inRange($bytes, '2000::/3')) {
            return false;
        }
        foreach (['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'] as $range) {
            if (self::inRange($bytes, $range)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $address, string $range): bool
    {
        [$network, $prefix] = explode('/', $range);
        $network = inet_pton($network);
        $prefix = (int) $prefix;
        if ($network === false || strlen($address) !== strlen($network)) {
            return false;
        }
        $whole = intdiv($prefix, 8);
        $remaining = $prefix % 8;
        if (substr($address, 0, $whole) !== substr($network, 0, $whole)) {
            return false;
        }
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xff << (8 - $remaining)) & 0xff;

        return (ord($address[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }
}
