<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use SymSvel\Module\Mails\Mail\AppSmtpAuthenticatedTransport;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\AppSmtpDelivery;
use SymSvel\Module\Mails\Mail\AppSmtpDestination;
use SymSvel\Module\Mails\Mail\AppSmtpDestinationResolver;
use SymSvel\Module\Mails\Mail\AppSmtpDnsResolver;
use SymSvel\Module\Mails\Mail\AppSmtpNetworkException;
use SymSvel\Module\Mails\Mail\AppSmtpTransportFactory;
use SymSvel\Module\Mails\Mail\MailSenderIdentity;
use SymSvel\Module\Mails\Mail\RenderedMail;

final class AppSmtpTransportTest extends TestCase
{
    public function testNativeFactoryPinsBothIpFamiliesAndRequiresVerifiedTls(): void
    {
        $factory = new AppSmtpTransportFactory();
        foreach ([[465, '8.8.8.8', '8.8.8.8'], [587, '2606:4700:4700::1111', '[2606:4700:4700::1111]']] as [$port, $ip, $literal]) {
            $draft = new AppSmtpConfiguration('smtp.example.com', $port, 'login', 'password');
            $transport = $factory->create($draft, new AppSmtpDestination($draft->host, $port, [$ip]));
            $stream = $transport->getStream();
            self::assertInstanceOf(SocketStream::class, $stream);
            self::assertSame($literal, $stream->getHost());
            self::assertSame($port, $stream->getPort());
            self::assertSame($port === 465, $stream->isTLS());
            self::assertTrue($transport->isTlsRequired());
            self::assertTrue($transport->isAutoTls());
            self::assertSame(8.0, $stream->getTimeout());
            $ssl = $stream->getStreamOptions()['ssl'];
            self::assertTrue($ssl['verify_peer']);
            self::assertTrue($ssl['verify_peer_name']);
            self::assertFalse($ssl['allow_self_signed']);
            self::assertTrue($ssl['SNI_enabled']);
            self::assertSame('smtp.example.com', $ssl['peer_name']);
            self::assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $ssl['crypto_method']);
        }
    }

    public function testNativeStartTlsPrecedesAuthAndMissingTlsFailsClosed(): void
    {
        $stream = new ScriptedSmtpStream([
            "220 ready\r\n", "250-host\r\n", "250-STARTTLS\r\n", "250 AUTH PLAIN\r\n",
            "220 TLS ready\r\n", "250-host\r\n", "250 AUTH PLAIN\r\n", "235 accepted\r\n", "221 bye\r\n",
        ]);
        $transport = new AppSmtpAuthenticatedTransport('8.8.8.8', 587, false, $stream);
        $transport->setUsername('login')->setPassword('password');
        $transport->start();
        $transport->stop();
        self::assertSame(['EHLO', 'STARTTLS', 'TLS_HANDSHAKE', 'EHLO', 'AUTH', 'QUIT'], $stream->commands);
        self::assertTrue($stream->authenticatedOverTls);

        $stream = new ScriptedSmtpStream(["220 ready\r\n", "250-host\r\n", "250 AUTH PLAIN\r\n"]);
        $transport = new AppSmtpAuthenticatedTransport('8.8.8.8', 587, false, $stream);
        $transport->setUsername('login')->setPassword('password');
        try {
            $transport->start();
            self::fail('TLS downgrade must fail.');
        } catch (TransportExceptionInterface) {
            self::assertSame(['EHLO'], $stream->commands);
            self::assertFalse($stream->authenticatedOverTls);
        }
    }

    public function testTlsWithoutAuthCannotReachMailFrom(): void
    {
        $stream = new ScriptedSmtpStream(["220 ready\r\n", "250 hello\r\n", "221 bye\r\n"]);
        $transport = new AppSmtpAuthenticatedTransport('8.8.8.8', 465, true, $stream);
        $transport->setUsername('login')->setPassword('password');
        try {
            $transport->send((new \Symfony\Component\Mime\Email())->from('sender@example.test')->to('owner@example.test')->subject('Test')->text('Test'));
            self::fail('Server without authentication must fail.');
        } catch (TransportExceptionInterface) {
            self::assertSame(['EHLO', 'QUIT'], $stream->commands);
        }
    }

    public function testDeliveryRejectsPrivateDnsBeforeCreatingSocket(): void
    {
        $dns = new class implements AppSmtpDnsResolver {
            public function addresses(string $host): array { return ['8.8.8.8', '127.0.0.1']; }
        };
        $delivery = new AppSmtpDelivery(new AppSmtpDestinationResolver($dns, new \SymSvel\Module\Mails\Mail\AppSmtpDestinationPolicy('smtp.example.com:587')), new AppSmtpTransportFactory());
        $this->expectException(AppSmtpNetworkException::class);
        $this->expectExceptionMessage('smtp_destination_denied');
        $delivery->send(new AppSmtpConfiguration('smtp.example.com', 587, 'login', 'password'),
            new RenderedMail('Test', '<p>Test</p>', 'Test'), 'owner@example.test', new MailSenderIdentity('sender@example.test'));
    }
}

/** Deterministic native Mailer protocol test: never opens a real socket. */
final class ScriptedSmtpStream extends AbstractStream
{
    private bool $tls = true;
    public array $commands = [];
    public bool $authenticatedOverTls = false;

    public function __construct(private array $replies) {}
    public function setHost(string $host): static { return $this; }
    public function setPort(int $port): static { return $this; }
    public function disableTls(): static { $this->tls = false; return $this; }
    public function isTLS(): bool { return $this->tls; }
    public function startTLS(): bool { $this->commands[] = 'TLS_HANDSHAKE'; $this->tls = true; return true; }
    public function initialize(): void {}
    public function readLine(): string { return array_shift($this->replies) ?? ''; }
    public function hasPendingData(): bool { return false; }
    public function write(string $bytes, bool $debug = true): void
    {
        $command = strtok($bytes, " \r\n");
        $this->commands[] = $command;
        if ($command === 'AUTH') $this->authenticatedOverTls = $this->tls;
    }
    protected function getReadConnectionDescription(): string { return 'scripted'; }
}
