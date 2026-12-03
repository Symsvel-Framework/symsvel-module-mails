<?php

declare(strict_types=1);

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\AppSmtpDestination;
use SymSvel\Module\Mails\Mail\AppSmtpTransportFactory;

require dirname(__DIR__, 4).'/vendor/autoload.php';

// Test-only loopback override. The production resolver must never admit it.
if ($argc !== 5) {
    exit(2);
}
[, $mode, $localPort, $peerName, $caFile] = $argv;
$port = $mode === 'implicit' ? 465 : 587;
$config = new AppSmtpConfiguration($peerName, $port, 'fixture-login', 'fixture-password');
$transport = (new AppSmtpTransportFactory())->create($config, new AppSmtpDestination($peerName, $port, ['8.8.8.8']));
$stream = $transport->getStream();
if (!$stream instanceof SocketStream || $stream->getHost() !== '8.8.8.8') {
    exit(3);
}
// Preserve the factory's verification, peer_name and crypto options exactly.
// Only the test target and ephemeral trust root differ from production.
$options = $stream->getStreamOptions();
if ($caFile !== '-') {
    $options['ssl']['cafile'] = $caFile;
}
if ($stream->getTimeout() !== 8.0) {
    exit(4);
}
$stream->setHost('127.0.0.1')->setPort((int) $localPort)->setStreamOptions($options);

$result = 0;
try {
    $transport->send((new Email())->from('sender@example.test')->to('owner@example.test')->subject('Fixture')->text('Synthetic TLS test.'));
} catch (TransportExceptionInterface) {
    $result = 10;
} finally {
    try {
        $transport->stop();
    } catch (Throwable) {
        // Fixture records all commands independently of the client's QUIT.
    }
    $stream->getDebug();
}
exit($result);
