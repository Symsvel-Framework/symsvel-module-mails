<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Mails\Mail\AppMailAccessDenied;
use SymSvel\Module\Mails\Mail\AppMailPreferences;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\AppMailVerificationException;
use SymSvel\Module\Mails\Mail\AppMailVerificationService;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationViolation;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Mail\MailTemplate;
use Twig\Environment;

/** Self-service only: identity and permissions are resolved by the guarded facade. */
#[Route('/api/mails', name: 'symsvel_mails_app_', format: 'json')]
final readonly class AppMailsController
{
    private const TEMPLATE_FIELDS = ['subject', 'html', 'text'];
    private const APPEARANCE_FIELDS = ['headerHtml', 'headerText', 'footerHtml', 'footerText', 'logoUrl', 'logoAlt', 'accentColor', 'backgroundColor'];

    public function __construct(
        private AppMailPreferences $preferences,
        private AppMailVerificationService $verification,
        private MailCustomizationRenderer $restricted,
        private Environment $twig,
        private \SymSvel\Module\Mails\Mail\MailAppearancePreview $appearancePreview,
        private \SymSvel\Module\Mails\Mail\AppMailTestSender $testSender,
    ) {}

    #[Route('/templates', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer): JsonResponse {
            $catalogue = $this->preferences->catalogue($bearer);
            return MailJsonRequest::reply([
                'data' => array_map(static fn (MailTemplate $template): array => [
                    'id' => $template->id,
                    'locales' => array_keys($template->locales),
                    'editable' => true,
                    'variables' => $template->variables,
                ], $catalogue['templates']),
                'appearanceLocales' => $catalogue['appearanceLocales'],
                'customTransportEnabled' => $catalogue['customTransportEnabled'],
            ]);
        });
    }

    #[Route('/templates/{id}/{locale}', name: 'show', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['GET'])]
    public function show(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($id, $locale): JsonResponse {
            $snapshot = $this->preferences->template($bearer, $id, $locale);
            $template = $snapshot['template'];
            $native = [];
            foreach ($template->locales[$locale] as $part => $path) {
                $native[$part] = $this->twig->getLoader()->getSourceContext($path)->getCode();
            }
            $variables = [];
            foreach ($template->customizationVariables ?? [] as $variable) {
                $metadata = get_object_vars($variable);
                $metadata['descriptionKey'] = 'app.'.substr($variable->descriptionKey, 3);
                $variables[] = $metadata;
            }
            $violation = null;
            if ($snapshot['value'] !== null) {
                try {
                    $this->restricted->validate($template, $snapshot['value']);
                } catch (MailCustomizationViolation $e) {
                    $violation = self::violation($e);
                }
            }
            return MailJsonRequest::reply(['data' => [
                'id' => $id,
                'locale' => $locale,
                'editable' => true,
                'variables' => $variables,
                'native' => $native,
                'revision' => $snapshot['revision'],
                'customization' => $snapshot['value'] === null ? null : get_object_vars($snapshot['value']),
                'violation' => $violation,
            ]]);
        });
    }

    #[Route('/templates/{id}/{locale}', name: 'update', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['PUT', 'DELETE'])]
    public function update(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $id, $locale): JsonResponse {
            $reset = $request->isMethod('DELETE');
            $payload = MailJsonRequest::writePayload($request, $reset ? [] : self::TEMPLATE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            $revision = $payload['revision'];
            unset($payload['revision']);
            $this->preferences->replaceTemplate($bearer, $id, $locale, $revision, new MailCustomization(...$payload));
            return MailJsonRequest::reply(['status' => $reset ? 'reset' : 'updated']);
        });
    }

    #[Route('/appearance/{locale}', name: 'appearance_show', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['GET'])]
    public function showAppearance(Request $request, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($locale): JsonResponse {
            $snapshot = $this->preferences->appearance($bearer, $locale);
            return MailJsonRequest::reply(['data' => [
                'locale' => $locale,
                'customization' => $snapshot['value'] === null ? null : get_object_vars($snapshot['value']),
                'effective' => $snapshot['effective'] === null ? null : get_object_vars($snapshot['effective']),
                'inherited' => $snapshot['value'] === null && $snapshot['effective'] !== null,
                'revision' => $snapshot['revision'],
                'violation' => $snapshot['violation'],
            ]]);
        });
    }

    #[Route('/appearance/{locale}', name: 'appearance_update', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['PUT', 'DELETE'])]
    public function updateAppearance(Request $request, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $locale): JsonResponse {
            $reset = $request->isMethod('DELETE');
            $payload = MailJsonRequest::writePayload($request, $reset ? [] : self::APPEARANCE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            $revision = $payload['revision'];
            unset($payload['revision']);
            $this->preferences->replaceAppearance($bearer, $locale, $revision, new MailAppearance(...$payload));
            return MailJsonRequest::reply(['status' => $reset ? 'reset' : 'updated']);
        });
    }

    #[Route('/sender', name: 'sender_show', methods: ['GET'])]
    public function showSender(Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer): JsonResponse {
            $snapshot = $this->preferences->sender($bearer);
            return MailJsonRequest::reply(['data' => [
                'customization' => $snapshot['value'] === null ? null : get_object_vars($snapshot['value']),
                'revision' => $snapshot['revision'],
                'verified' => $snapshot['verified'],
            ]]);
        });
    }

    #[Route('/sender', name: 'sender_update', methods: ['PUT', 'DELETE'])]
    public function updateSender(Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            $reset = $request->isMethod('DELETE');
            $payload = MailJsonRequest::writePayload($request, $reset ? [] : ['email', 'name']);
            if ($payload instanceof JsonResponse) return $payload;
            $revision = $payload['revision'];
            unset($payload['revision']);
            try {
                $draft = new AppMailSenderDraft(...$payload);
            } catch (\InvalidArgumentException) {
                return MailJsonRequest::failure(422, 'invalid_sender');
            }
            $this->preferences->replaceSender($bearer, $revision, $draft);
            return MailJsonRequest::reply(['status' => $reset ? 'reset' : 'updated']);
        });
    }

    #[Route('/sender/verification', name: 'sender_verification', methods: ['POST'])]
    public function requestVerification(Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            $payload = MailJsonRequest::writePayload($request, ['locale']);
            if ($payload instanceof JsonResponse) return $payload;
            if ($payload['revision'] === null || !in_array($payload['locale'], ['en', 'fr'], true)) {
                return MailJsonRequest::failure(400, 'invalid_request');
            }
            $status = $this->verification->request($bearer, $payload['revision'], $payload['locale']);
            return MailJsonRequest::reply(['status' => $status], $status === 'accepted' ? 202 : 200);
        });
    }

    #[Route('/sender/verification/confirm', name: 'sender_confirm', methods: ['POST'])]
    public function confirmVerification(Request $request): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request): JsonResponse {
            $payload = MailJsonRequest::payload($request, ['code']);
            if ($payload instanceof JsonResponse) return $payload;
            if ($payload['code'] === null || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $payload['code'])) {
                return MailJsonRequest::failure(400, 'invalid_request');
            }
            return $this->verification->confirm($bearer, $payload['code'])
                ? MailJsonRequest::reply(['status' => 'verified'])
                : MailJsonRequest::failure(409, 'sender_verification_invalid');
        });
    }

    #[Route('/templates/{id}/{locale}/preview', name: 'preview', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function preview(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $id, $locale): JsonResponse {
            $payload = MailJsonRequest::payload($request, self::TEMPLATE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            return MailJsonRequest::reply(['data' => get_object_vars(
                $this->preferences->preview($bearer, $id, $locale, new MailCustomization(...$payload)),
            )]);
        });
    }

    #[Route('/appearance/{locale}/preview', name: 'appearance_preview', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function previewAppearance(Request $request, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $locale): JsonResponse {
            $payload = MailJsonRequest::payload($request, self::APPEARANCE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            return MailJsonRequest::reply(['data' => get_object_vars($this->preferences->previewAppearance(
                $bearer, $locale, new MailAppearance(...$payload), $this->appearancePreview,
            ))]);
        });
    }

    #[Route('/templates/{id}/{locale}/test-send', name: 'test_send', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function testSend(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $id, $locale): JsonResponse {
            $payload = MailJsonRequest::payload($request, self::TEMPLATE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            $this->preferences->testTemplate($bearer, $id, $locale, new MailCustomization(...$payload), $this->testSender);
            return MailJsonRequest::reply(['status' => 'accepted'], 202);
        });
    }

    #[Route('/appearance/{locale}/test-send', name: 'appearance_test_send', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function testSendAppearance(Request $request, string $locale): JsonResponse
    {
        return $this->run($request, function (string $bearer) use ($request, $locale): JsonResponse {
            $payload = MailJsonRequest::payload($request, self::APPEARANCE_FIELDS);
            if ($payload instanceof JsonResponse) return $payload;
            $this->preferences->testAppearance($bearer, $locale, new MailAppearance(...$payload), $this->appearancePreview, $this->testSender);
            return MailJsonRequest::reply(['status' => 'accepted'], 202);
        });
    }

    /** @param callable(string): JsonResponse $operation */
    private function run(Request $request, callable $operation): JsonResponse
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
        } catch (MailCustomizationViolation $e) {
            return MailJsonRequest::reply(['error' => self::violation($e)], in_array($e->reason, ['not_found', 'unknown_locale'], true) ? 404 : 422);
        } catch (AppMailVerificationException|\SymSvel\Module\Mails\Mail\MailTestSendException $e) {
            return MailJsonRequest::failure($e->status, $e->reason);
        } catch (\SymSvel\Module\Mails\Mail\AppSmtpNetworkException $e) {
            return MailJsonRequest::failure(503, $e->reason);
        }
    }

    private static function violation(MailCustomizationViolation $e): array
    {
        return ['code' => $e->reason, 'part' => $e->part, 'variable' => $e->variable];
    }
}
