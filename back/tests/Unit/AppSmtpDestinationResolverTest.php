<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\AppSmtpDestinationResolver;
use SymSvel\Module\Mails\Mail\AppSmtpDestinationPolicy;
use SymSvel\Module\Mails\Mail\AppSmtpDnsResolver;
use SymSvel\Module\Mails\Mail\AppSmtpNetworkException;
use SymSvel\Module\Mails\Mail\AppSmtpPublicAddress;

final class AppSmtpDestinationResolverTest extends TestCase
{
    #[DataProvider('blockedAddresses')]
    public function testSpecialAddressesAreRejected(string $address): void
    {
        self::assertFalse(AppSmtpPublicAddress::allows($address), $address);
    }

    public static function blockedAddresses(): iterable
    {
        foreach (['127.0.0.1', '0.0.0.0', '10.0.0.1', '100.64.0.1', '100.127.255.255',
            '169.254.169.254', '172.16.0.1', '192.168.0.1', '192.0.0.9', '192.0.2.1',
            '192.88.99.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1',
            '240.0.0.1', '255.255.255.255', '::', '::1', '::ffff:8.8.8.8',
            '::ffff:127.0.0.1', '::8.8.8.8', '64:ff9b::808:808', 'fc00::1', 'fe80::1',
            'ff02::1', '2001::1', '2001:db8::1', '2002:0808:0808::1', '3fff::1',
            'fe80::1%eth0', '2130706433', '0x7f000001', '8.8.8.8:587', 'not-an-address'] as $address) {
            yield [$address];
        }
    }

    public function testDeploymentPolicyDeniesBeforeDnsAndMatchesExactEndpoint(): void
    {
        $dns = new class implements AppSmtpDnsResolver {
            public int $calls = 0;
            public function addresses(string $host): array { ++$this->calls; return ['8.8.8.8']; }
        };
        $configuration = new AppSmtpConfiguration('smtp.example.com', 587, 'login', 'password');
        foreach (['', '*.example.com:587', 'example.com:587', 'smtp.example.com:465',
            'smtp.example.com:587,invalid', 'smtp.example.com:587,localhost:465'] as $rules) {
            try {
                (new AppSmtpDestinationResolver($dns, new AppSmtpDestinationPolicy($rules)))->resolve($configuration);
                self::fail('Unapproved endpoint must be rejected before DNS.');
            } catch (AppSmtpNetworkException $e) {
                self::assertSame('smtp_destination_denied', $e->reason);
            }
        }
        self::assertSame(0, $dns->calls);
        $resolver = new AppSmtpDestinationResolver($dns, new AppSmtpDestinationPolicy(' SMTP.EXAMPLE.COM:587 , other.example.com:465 '));
        self::assertSame('8.8.8.8:587', $resolver->resolve($configuration)->socketAddress());
        self::assertSame(1, $dns->calls);
    }

    public function testAllAddressesAreCheckedAndOneResolutionIsPinned(): void
    {
        $dns = new class implements AppSmtpDnsResolver {
            public int $calls = 0;
            public function addresses(string $host): array
            {
                if ($host !== 'smtp.example.com') throw new \LogicException('Unexpected DNS name.');
                return ++$this->calls === 1
                    ? ['2606:4700:4700:0:0:0:0:1111', '8.8.8.8', '2606:4700:4700::1111']
                    : ['8.8.8.8', '127.0.0.1'];
            }
        };
        $resolver = new AppSmtpDestinationResolver($dns, new AppSmtpDestinationPolicy('smtp.example.com:465,smtp.example.com:587'));
        $configuration = new AppSmtpConfiguration('smtp.example.com', 587, 'login', 'password');
        $destination = $resolver->resolve($configuration);
        self::assertSame('smtp.example.com', $destination->host);
        self::assertSame(['2606:4700:4700::1111', '8.8.8.8'], $destination->addresses);
        self::assertSame('[2606:4700:4700::1111]:587', $destination->socketAddress());
        self::assertSame(1, $dns->calls);
        try {
            $resolver->resolve($configuration);
            self::fail('Mixed public/private DNS must be rejected.');
        } catch (AppSmtpNetworkException $e) {
            self::assertSame('smtp_destination_denied', $e->reason);
        }
        // The existing snapshot cannot be mutated by a later DNS response.
        self::assertSame('[2606:4700:4700::1111]:587', $destination->socketAddress());
        self::assertSame(2, $dns->calls);
    }

    public function testEmptyAndExcessiveAnswersFailClosed(): void
    {
        $dns = new class implements AppSmtpDnsResolver {
            public array $answer = [];
            public function addresses(string $host): array { return $this->answer; }
        };
        $resolver = new AppSmtpDestinationResolver($dns, new AppSmtpDestinationPolicy('smtp.example.com:465,smtp.example.com:587'));
        $configuration = new AppSmtpConfiguration('smtp.example.com', 465, 'login', 'password');
        foreach ([[[], 'smtp_dns_failed'], [array_fill(0, 65, '8.8.8.8'), 'smtp_destination_denied']] as [$answer, $reason]) {
            $dns->answer = $answer;
            try {
                $resolver->resolve($configuration);
                self::fail('Invalid DNS answer must be rejected.');
            } catch (AppSmtpNetworkException $e) {
                self::assertSame($reason, $e->reason);
            }
        }
        $dns->answer = ['8.8.8.8'];
        self::assertSame('8.8.8.8:465', $resolver->resolve($configuration)->socketAddress());
    }
}
