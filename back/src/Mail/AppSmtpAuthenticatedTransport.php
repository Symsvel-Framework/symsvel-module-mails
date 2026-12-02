<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

/** Internal one-message transport. Symfony owns all SMTP commands and TLS negotiation. */
final class AppSmtpAuthenticatedTransport extends EsmtpTransport
{
    private AppSmtpAuthentication $authentication;

    public function __construct(string $host, int $port, bool $tls, ?AbstractStream $stream = null)
    {
        $this->authentication = new AppSmtpAuthentication();
        parent::__construct($host, $port, $tls, null, null, $stream, [
            $this->authentication->wrap(new CramMd5Authenticator()),
            $this->authentication->wrap(new LoginAuthenticator()),
            $this->authentication->wrap(new PlainAuthenticator()),
        ]);
        $this->setAutoTls(true)->setRequireTls(true);
    }

    public function start(): void
    {
        parent::start();
        // Native Mailer can otherwise proceed without AUTH when the server
        // does not advertise it. Reject before MAIL FROM, even on TLS.
        if (!$this->authentication->authenticated()) {
            $this->stop();
            throw new TransportException('SMTP authentication is required.');
        }
    }

    public function stop(): void
    {
        try {
            parent::stop();
        } finally {
            $this->authentication->reset();
        }
    }
}
