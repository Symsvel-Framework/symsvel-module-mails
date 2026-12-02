<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Mails\Mail\AppMailAccessDenied;
use SymSvel\Module\Mails\Mail\AppMailTransportPreferences;
use SymSvel\Module\Mails\Mail\AppSmtpConfiguration;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;

/** Owner-bound configuration, self-test and explicit transport selection. */
#[Route('/api/mails/transport', name: 'symsvel_mails_app_transport_', format: 'json')]
final readonly class AppMailTransportController
{
    public function __construct(
        private AppMailTransportPreferences $preferences,
        private \SymSvel\Module\Mails\Mail\AppMailTransportTest $tester,
    ) {}

    #[Route('', name: 'show', methods: ['GET'])]
    public function show(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->run($request, fn (string $bearer): JsonResponse =>
            MailJsonRequest::reply(['data' => $this->preferences->read($bearer)]));
    }

    #[Route('', name: 'replace', methods: ['PUT'])]
    public function replace(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            if (strlen($request->getContent()) > 8192) {
                return MailJsonRequest::failure(400, 'invalid_request');
            }
            $payload = MailJsonRequest::writePayload($request, ['host', 'port', 'username', 'password']);
            if ($payload instanceof JsonResponse) {
                return $payload;
            }
            if ($payload['host'] === null || !in_array($payload['port'], ['465', '587'], true)
                || $payload['username'] === null || $payload['password'] === null) {
                return MailJsonRequest::failure(422, 'invalid_smtp_configuration');
            }
            try {
                $draft = new AppSmtpConfiguration($payload['host'], (int) $payload['port'], $payload['username'], $payload['password']);
            } catch (\InvalidArgumentException) {
                return MailJsonRequest::failure(422, 'invalid_smtp_configuration');
            } finally {
                unset($payload['password']);
            }
            $this->preferences->replace($bearer, $payload['revision'], $draft);
            return MailJsonRequest::reply(['status' => 'updated']);
        });
    }

    #[Route('', name: 'reset', methods: ['DELETE'])]
    public function reset(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            $payload = MailJsonRequest::writePayload($request, []);
            if ($payload instanceof JsonResponse) {
                return $payload;
            }
            $this->preferences->replace($bearer, $payload['revision'], null);
            return MailJsonRequest::reply(['status' => 'reset']);
        });
    }

    #[Route('/test-send', name: 'test_send', methods: ['POST'])]
    public function testSend(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            $payload = MailJsonRequest::writePayload($request, ['locale']);
            if ($payload instanceof JsonResponse) return $payload;
            if ($payload['revision'] === null || !in_array($payload['locale'], ['en', 'fr'], true)) {
                return MailJsonRequest::failure(400, 'invalid_request');
            }
            $revision = $this->tester->test($bearer, $payload['revision'], $payload['locale']);
            return MailJsonRequest::reply(['status' => 'accepted', 'revision' => $revision], 202);
        });
    }

    #[Route('/activate', name: 'activate', methods: ['POST'])]
    public function activate(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->selection($request, true);
    }

    #[Route('/deactivate', name: 'deactivate', methods: ['POST'])]
    public function deactivate(#[\SensitiveParameter] Request $request): JsonResponse
    {
        return $this->selection($request, false);
    }

    private function selection(#[\SensitiveParameter] Request $request, bool $active): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $active): JsonResponse {
            $payload = MailJsonRequest::writePayload($request, []);
            if ($payload instanceof JsonResponse) return $payload;
            if ($payload['revision'] === null) return MailJsonRequest::failure(400, 'invalid_request');
            $revision = $this->preferences->select($bearer, $payload['revision'], $active);
            return MailJsonRequest::reply(['status' => $active ? 'activated' : 'deactivated', 'revision' => $revision]);
        });
    }

    /** @param callable(string): JsonResponse $operation */
    private function run(#[\SensitiveParameter] Request $request, callable $operation): JsonResponse
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/D', $request->headers->get('Authorization', ''), $found)) {
            return MailJsonRequest::failure(401, 'unauthorized');
        }
        try {
            return $operation($found[1]);
        } catch (AppMailAccessDenied $e) {
            return $e->reason === 'app_account_unavailable'
                ? MailJsonRequest::failure(401, 'unauthorized')
                : MailJsonRequest::failure(403, $e->reason);
        } catch (MailRevisionConflict) {
            return MailJsonRequest::failure(409, 'revision_conflict');
        } catch (\SymSvel\Module\Mails\Mail\MailTestSendException $e) {
            return MailJsonRequest::failure($e->status, $e->reason);
        } catch (\SymSvel\Module\Mails\Mail\AppSmtpNetworkException $e) {
            return MailJsonRequest::failure(503, $e->reason);
        }
    }
}
