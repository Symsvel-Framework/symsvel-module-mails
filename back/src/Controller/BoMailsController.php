<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceManager;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationManager;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationViolation;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Permission\MailsPermissionProvider;
use Twig\Environment;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use SymSvel\Module\Mails\Mail\RenderedMail;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymSvel\Module\Mails\Mail\MailTestSender;
use SymSvel\Module\Mails\Mail\MailTestSendException;

#[Route('/apibo/mails', name: 'symsvel_mails_bo_', format: 'json')]
final readonly class BoMailsController
{
    private const TEMPLATE_FIELDS = ['subject', 'html', 'text'];
    private const APPEARANCE_FIELDS = ['headerHtml', 'headerText', 'footerHtml', 'footerText', 'logoUrl', 'logoAlt', 'accentColor', 'backgroundColor'];

    public function __construct(
        private BoAccessGate $access,
        private MailTemplateRegistry $registry,
        private MailCustomizationRepositoryInterface $customizations,
        private MailCustomizationManager $customizationManager,
        private MailCustomizationRenderer $customizationRenderer,
        private MailAppearanceRepositoryInterface $appearances,
        private MailAppearanceManager $appearanceManager,
        private MailAppearanceRenderer $appearanceRenderer,
        private Environment $twig,
        private RegisteredMailRenderer $registeredRenderer,
        private TranslatorInterface $translator,
        private ?MailTestSender $testSender = null,
    ) {}

    #[Route('/templates', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        if ($denied = $this->authorize($request, 'list')) {
            return $denied;
        }
        $permissions = ['list' => true];
        foreach (MailsPermissionProvider::ACTIONS as $action) {
            if ($action !== 'list') {
                $permissions[$action] = $this->access->check($request, 'mails', $action)->allowed();
            }
        }
        $data = array_map(static fn (MailTemplate $template): array => [
            'id' => $template->id,
            'locales' => array_keys($template->locales),
            'editable' => $template->isCustomizable(),
            'variables' => $template->variables,
        ], $this->registry->all());

        return self::reply(['data' => $data, 'appearanceLocales' => $this->appearanceLocales(), 'permissions' => $permissions, 'testSendAvailable' => $permissions['test:send'] && ($this->testSender?->available() ?? false)]);
    }

    #[Route('/templates/{id}/{locale}', name: 'show', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['GET'])]
    public function show(Request $request, string $id, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'list')) {
            return $denied;
        }
        $template = $this->template($id, $locale);
        if ($template === null) {
            return self::failure(404, 'not_found');
        }
        $snapshot = $this->customizations->snapshot($id, $locale);
        $stored = $snapshot['value'];
        $native = [];
        foreach ($template->locales[$locale] as $part => $path) {
            $native[$part] = $this->twig->getLoader()->getSourceContext($path)->getCode();
        }
        $variables = [];
        foreach ($template->variables as $name) {
            $variables[$name] = ['name' => $name, 'descriptionKey' => null, 'requiredIn' => [], 'kind' => null];
        }
        foreach ($template->customizationVariables ?? [] as $definition) {
            $variables[$definition->name] = get_object_vars($definition);
        }
        $violation = null;
        if ($stored !== null) {
            try {
                $this->customizationRenderer->validate($template, $stored);
            } catch (MailCustomizationViolation $e) {
                $violation = self::violationData($e);
            }
        }

        return self::reply(['data' => [
            'id' => $id,
            'locale' => $locale,
            'editable' => $template->isCustomizable(),
            'variables' => array_values($variables),
            'native' => $native,
            'revision' => $snapshot['revision'],
            'customization' => $stored === null ? null : get_object_vars($stored),
            'violation' => $violation,
        ]]);
    }

    #[Route('/templates/{id}/{locale}', name: 'update', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['PUT'])]
    public function update(Request $request, string $id, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'templates:edit')) {
            return $denied;
        }
        $template = $this->template($id, $locale);
        if ($template === null) {
            return self::failure(404, 'not_found');
        }
        if (!$template->isCustomizable()) {
            return self::failure(409, 'template_not_editable');
        }
        $payload = self::writePayload($request, self::TEMPLATE_FIELDS);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        $revision = $payload['revision'];
        unset($payload['revision']);
        $snapshot = $this->customizations->snapshot($id, $locale);
        if ($snapshot['revision'] !== $revision) {
            return self::failure(409, 'revision_conflict');
        }
        // The ACL comparison and the eventual CAS refer to the same snapshot.
        // A concurrent write changes its revision and cannot be removed by this request.
        if (in_array(null, $payload, true) && ($denied = $this->authorize($request, 'templates:reset'))) {
            foreach (self::TEMPLATE_FIELDS as $field) {
                if ($payload[$field] === null && $snapshot['value']?->{$field} !== null) {
                    return $denied;
                }
            }
        }
        try {
            $this->customizationManager->saveIfCurrent($id, $locale, $revision, new MailCustomization(...$payload));
        } catch (MailRevisionConflict) {
            return self::failure(409, 'revision_conflict');
        } catch (MailCustomizationViolation $e) {
            return self::reply(['error' => self::violationData($e)], 422);
        }

        return self::reply(['status' => 'updated']);
    }

    #[Route('/templates/{id}/{locale}', name: 'reset', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['DELETE'])]
    public function reset(Request $request, string $id, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'templates:reset')) {
            return $denied;
        }
        if ($this->template($id, $locale) === null) {
            return self::failure(404, 'not_found');
        }
        $payload = self::writePayload($request, []);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        try {
            $this->customizationManager->resetIfCurrent($id, $locale, $payload['revision']);
        } catch (MailRevisionConflict) {
            return self::failure(409, 'revision_conflict');
        }

        return self::reply(['status' => 'reset']);
    }

    #[Route('/appearance/{locale}', name: 'appearance_show', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['GET'])]
    public function showAppearance(Request $request, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'list')) {
            return $denied;
        }
        if (!in_array($locale, $this->appearanceLocales(), true)) {
            return self::failure(404, 'not_found');
        }
        $snapshot = $this->appearances->snapshot($locale);
        $stored = $snapshot['value'];
        $effective = $stored ?? ($locale === 'en' ? null : $this->appearances->find('en'));
        $violation = null;
        if ($effective !== null) {
            try {
                $this->appearanceRenderer->validate($effective);
            } catch (MailCustomizationViolation $e) {
                $violation = self::violationData($e);
            }
        }

        return self::reply(['data' => [
            'locale' => $locale,
            'customization' => $stored === null ? null : get_object_vars($stored),
            'effective' => $effective === null ? null : get_object_vars($effective),
            'inherited' => $stored === null && $effective !== null,
            'revision' => $snapshot['revision'],
            'violation' => $violation,
        ]]);
    }

    #[Route('/appearance/{locale}', name: 'appearance_update', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['PUT'])]
    public function updateAppearance(Request $request, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'appearance:edit')) {
            return $denied;
        }
        if (!in_array($locale, $this->appearanceLocales(), true)) {
            return self::failure(404, 'not_found');
        }
        $payload = self::writePayload($request, self::APPEARANCE_FIELDS);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        $revision = $payload['revision'];
        unset($payload['revision']);
        try {
            $this->appearanceManager->saveIfCurrent($locale, $revision, new MailAppearance(...$payload));
        } catch (MailRevisionConflict) {
            return self::failure(409, 'revision_conflict');
        } catch (MailCustomizationViolation $e) {
            return self::reply(['error' => self::violationData($e)], 422);
        }

        return self::reply(['status' => 'updated']);
    }

    #[Route('/appearance/{locale}', name: 'appearance_reset', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['DELETE'])]
    public function resetAppearance(Request $request, string $locale): JsonResponse
    {
        if ($denied = $this->authorize($request, 'appearance:edit')) {
            return $denied;
        }
        if (!in_array($locale, $this->appearanceLocales(), true)) {
            return self::failure(404, 'not_found');
        }
        $payload = self::writePayload($request, []);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        try {
            $this->appearanceManager->resetIfCurrent($locale, $payload['revision']);
        } catch (MailRevisionConflict) {
            return self::failure(409, 'revision_conflict');
        }

        return self::reply(['status' => 'reset']);
    }

    #[Route('/templates/{id}/{locale}/preview', name: 'preview', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function preview(Request $request, string $id, string $locale): JsonResponse
    {
        $mail = $this->renderTemplateDraft($request, $id, $locale);

        return $mail instanceof JsonResponse ? $mail : self::reply(['data' => get_object_vars($mail)]);
    }

    private function renderTemplateDraft(Request $request, string $id, string $locale): RenderedMail|JsonResponse
    {
        if ($denied = $this->authorize($request, 'list')) {
            return $denied;
        }
        if ($denied = $this->authorize($request, 'templates:edit')) {
            return $denied;
        }
        $template = $this->template($id, $locale);
        if ($template === null) {
            return self::failure(404, 'not_found');
        }
        if (!$template->isCustomizable()) {
            return self::failure(409, 'template_not_editable');
        }
        $payload = self::payload($request, self::TEMPLATE_FIELDS);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        try {
            $mail = $this->registeredRenderer->preview($id, $locale, new MailCustomization(...$payload));
        } catch (MailCustomizationViolation $e) {
            return self::reply(['error' => self::violationData($e)], 422);
        }

        return $mail;
    }

    #[Route('/appearance/{locale}/preview', name: 'appearance_preview', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function previewAppearance(Request $request, string $locale): JsonResponse
    {
        $mail = $this->renderAppearanceDraft($request, $locale);

        return $mail instanceof JsonResponse ? $mail : self::reply(['data' => get_object_vars($mail)]);
    }

    private function renderAppearanceDraft(Request $request, string $locale): RenderedMail|JsonResponse
    {
        if ($denied = $this->authorize($request, 'list')) {
            return $denied;
        }
        if ($denied = $this->authorize($request, 'appearance:edit')) {
            return $denied;
        }
        if (!in_array($locale, $this->appearanceLocales(), true)) {
            return self::failure(404, 'not_found');
        }
        $payload = self::payload($request, self::APPEARANCE_FIELDS);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        try {
            $appearance = new MailAppearance(...$payload);
            // Empty appearance means reset; mirror the effective EN fallback.
            if ($appearance->isEmpty() && $locale !== 'en') {
                $appearance = $this->appearances->find('en') ?? $appearance;
            }
            $sampleLocale = str_starts_with($locale, 'fr') ? 'fr' : 'en';
            $subject = $this->translator->trans('preview.subject', [], 'mails', $sampleLocale);
            $text = $this->translator->trans('preview.body', [], 'mails', $sampleLocale);
            $label = $this->translator->trans('preview.link', [], 'mails', $sampleLocale);
            $url = 'https://example.invalid/mail-preview';
            $html = $this->customizationRenderer->renderStaticPart(
                '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p><p><a href="'.$url.'" data-mail-button="true">'.htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</a></p>',
                'html',
                $appearance->accentColor,
            );
            $mail = $this->appearanceRenderer->apply(new RenderedMail($subject, $html, $text."\n".$url), $appearance, $locale);
        } catch (MailCustomizationViolation $e) {
            return self::reply(['error' => self::violationData($e)], 422);
        }

        return $mail;
    }

    #[Route('/templates/{id}/{locale}/test-send', name: 'test_send', requirements: ['id' => '[a-z][a-z0-9_.-]+', 'locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function testSend(Request $request, string $id, string $locale): JsonResponse
    {
        return $this->sendTest($request, $locale, fn () => $this->renderTemplateDraft($request, $id, $locale));
    }

    #[Route('/appearance/{locale}/test-send', name: 'appearance_test_send', requirements: ['locale' => '[a-z]{2}(?:_[A-Z]{2})?'], methods: ['POST'])]
    public function testSendAppearance(Request $request, string $locale): JsonResponse
    {
        return $this->sendTest($request, $locale, fn () => $this->renderAppearanceDraft($request, $locale));
    }

    /** @param callable(): (RenderedMail|JsonResponse) $render */
    private function sendTest(Request $request, string $locale, callable $render): JsonResponse
    {
        $decision = $this->access->check($request, 'mails', 'test:send');
        if (!$decision->allowed()) {
            return self::failure($decision->status, $decision->status === 401 ? 'unauthorized' : 'forbidden');
        }
        // The same list/edit ACLs and strict JSON/rendering contract as preview.
        $mail = $render();
        if ($mail instanceof JsonResponse) {
            return $mail;
        }
        if ($this->testSender === null || !$this->testSender->available() || $decision->actorId === null) {
            return self::failure(409, 'test_recipient_unavailable');
        }
        try {
            $this->testSender->send($decision->actorId, $locale, $mail);
        } catch (MailTestSendException $e) {
            return self::failure($e->status, $e->reason);
        }

        return self::reply(['status' => 'accepted']);
    }

    private function authorize(Request $request, string $action): ?JsonResponse
    {
        $decision = $this->access->check($request, 'mails', $action);

        return $decision->allowed() ? null : self::failure($decision->status, $decision->status === 401 ? 'unauthorized' : 'forbidden');
    }

    private function template(string $id, string $locale): ?MailTemplate
    {
        if (strlen($id) > 190) {
            return null;
        }
        try {
            $template = $this->registry->get($id);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return isset($template->locales[$locale]) ? $template : null;
    }

    private function appearanceLocales(): array
    {
        $locales = ['en', 'fr'];
        foreach ($this->registry->all() as $template) {
            $locales = array_merge($locales, array_keys($template->locales));
        }
        $locales = array_values(array_unique($locales));
        sort($locales);

        return $locales;
    }

    private static function writePayload(Request $request, array $fields): array|JsonResponse
    {
        $payload = self::payload($request, [...$fields, 'revision']);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }
        if ($payload['revision'] !== null && !preg_match('/^[a-f0-9]{32}$/D', $payload['revision'])) {
            return self::failure(400, 'invalid_request');
        }

        return $payload;
    }

    private static function payload(Request $request, array $fields): array|JsonResponse
    {
        $media = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''))[0]));
        if ($media !== 'application/json') {
            return self::failure(415, 'unsupported_media_type');
        }
        $raw = $request->getContent();
        if (strlen($raw) > 524288) {
            return self::failure(400, 'invalid_request');
        }
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::failure(400, 'invalid_request');
        }
        if (!is_array($decoded) || array_is_list($decoded) || count($decoded) !== count($fields)
            || array_diff(array_keys($decoded), $fields) !== []) {
            return self::failure(400, 'invalid_request');
        }
        foreach ($decoded as $value) {
            if ($value !== null && (!is_string($value) || strlen($value) > 65536)) {
                return self::failure(400, 'invalid_request');
            }
        }

        return $decoded;
    }

    private static function violationData(MailCustomizationViolation $e): array
    {
        return ['code' => $e->reason, 'part' => $e->part, 'variable' => $e->variable];
    }

    private static function failure(int $status, string $code): JsonResponse
    {
        return self::reply(['error' => ['code' => $code]], $status);
    }

    private static function reply(array $payload, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
