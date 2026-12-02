<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/** Builds a fresh native Mailer transport for an already validated destination. */
final class AppSmtpTransportFactory
{
    public function create(#[\SensitiveParameter] AppSmtpConfiguration $configuration, AppSmtpDestination $destination): AppSmtpAuthenticatedTransport
    {
        if ($configuration->host !== $destination->host || $configuration->port !== $destination->port
            || !extension_loaded('openssl')) {
            throw new AppSmtpNetworkException('smtp_destination_denied');
        }
        $ip = $destination->addresses[0];
        $literal = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $transport = new AppSmtpAuthenticatedTransport($literal, $configuration->port, $configuration->port === 465);
        $stream = $transport->getStream();
        if (!$stream instanceof SocketStream) {
            throw new \LogicException('Expected native SMTP socket stream.');
        }
        // PHP uses peer_name for both certificate name verification and SNI.
        // The socket host remains a literal IP; no second DNS lookup.
        $stream->setTimeout(8.0)->setStreamOptions(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $configuration->host,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'disable_compression' => true,
        ]]);
        $transport->setUsername($configuration->username)->setPassword($configuration->password());

        return $transport;
    }
}
