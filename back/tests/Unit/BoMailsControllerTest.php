<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Mails\Controller\BoMailsController;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceManager;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationManager;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateProviderInterface;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Mail\MailTemplateVariable;
use SymSvel\Module\Mails\Permission\MailsPermissionProvider;
use Twig\Environment;
use SymSvel\Module\Mails\Mail\MailRevisionConflict;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\ArrayLoader as TranslationArrayLoader;
use Twig\Loader\ArrayLoader;

final class BoMailsControllerTest extends TestCase
{
    private const ID = 'auth.bo.password_reset';
    private const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function fixture(array $allowed, int $deniedStatus = 403): array
    {
        $gate = $this->createMock(BoAccessGate::class);
        $gate->method('check')->willReturnCallback(static function (Request $request, string $resource, string $action) use ($allowed, $deniedStatus) {
            self::assertSame('mails', $resource);
            return in_array($action, $allowed, true)
                ? new BoAccessDecision(200, 1, 'ROLE_ADMIN')
                : new BoAccessDecision($deniedStatus);
        });
        $provider = new class implements MailTemplateProviderInterface {
            public function templates(): iterable
            {
                $paths = ['en' => ['subject' => 's', 'html' => 'h', 'text' => 't']];
                yield new MailTemplate('auth.bo.password_reset', $paths, ['resetUrl'], [
                    new MailTemplateVariable('resetUrl', 'bo.auth.mail.reset_url', ['html', 'text'], 'url'),
                ]);
                yield new MailTemplate('legacy.notice', $paths);
            }
        };
        $registry = new MailTemplateRegistry([$provider]);
        $store = $this->createMock(MailCustomizationRepositoryInterface::class);
        $appearance = $this->createMock(MailAppearanceRepositoryInterface::class);
        $restricted = new MailCustomizationRenderer();
        $appearanceRenderer = new MailAppearanceRenderer($restricted);
        $twig = new Environment(new ArrayLoader(['s' => 'Reset', 'h' => '<a href="{{ resetUrl }}">Reset</a>', 't' => '{{ resetUrl }}']));
        $translator = new Translator('en');
        $translator->addLoader('array', new TranslationArrayLoader());
        $translator->addResource('array', ['preview.subject' => 'Sample message', 'preview.body' => 'Sample body', 'preview.link' => 'Open link'], 'en', 'mails');
        $translator->addResource('array', ['preview.subject' => 'Exemple de message', 'preview.body' => 'Exemple', 'preview.link' => 'Ouvrir'], 'fr', 'mails');
        $controller = new BoMailsController($gate, $registry, $store,
            new MailCustomizationManager($registry, $store, $restricted), $restricted,
            $appearance, new MailAppearanceManager($appearance, $appearanceRenderer), $appearanceRenderer,
            $twig, new RegisteredMailRenderer($registry, $twig, $store, $restricted, null, $appearance, $appearanceRenderer), $translator);
        return [$controller, $store, $appearance];
    }

    private static function request(array $payload = [], string $contentType = 'application/json'): Request
    {
        return Request::create('/apibo/mails', 'PUT', [], [], [], ['CONTENT_TYPE' => $contentType], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function write(array $payload = [], ?string $revision = null): Request
    {
        return self::request($payload + ['revision' => $revision]);
    }

    private static function body(\Symfony\Component\HttpFoundation\JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testReadOnlyCatalogueExposesNativeSourcesAndContractNotRuntimeValues(): void
    {
        [$controller, $store] = $this->fixture(['list']);
        $store->method('snapshot')->willReturn(['value' => null, 'revision' => null]);
        $list = $controller->list(self::request());
        self::assertTrue($list->headers->hasCacheControlDirective('no-store'));
        $data = self::body($list);
        self::assertSame(['en', 'fr'], $data['appearanceLocales']);
        self::assertFalse($data['permissions']['templates:edit']);
        self::assertTrue($data['data'][0]['editable']);
        self::assertFalse($data['data'][1]['editable']);
        $detail = self::body($controller->show(self::request(), self::ID, 'en'))['data'];
        self::assertSame('{{ resetUrl }}', $detail['native']['text']);
        self::assertSame(['html', 'text'], $detail['variables'][0]['requiredIn']);
        self::assertSame('bo.auth.mail.reset_url', $detail['variables'][0]['descriptionKey']);
        self::assertNull($detail['customization']);
        self::assertNull($detail['revision']);
    }

    #[DataProvider('denials')]
    public function testEveryEndpointRejectsDeniedIdentityBeforeStorage(int $status): void
    {
        [$controller, $store, $appearance] = $this->fixture([], $status);
        foreach ([$store, $appearance] as $repo) {
            foreach (['find', 'snapshot', 'save', 'delete', 'replaceIfCurrent'] as $method) {
                $repo->expects(self::never())->method($method);
            }
        }
        $r = self::request();
        foreach ([
            $controller->list($r), $controller->alerts($r), $controller->show($r, self::ID, 'en'),
            $controller->update($r, self::ID, 'en'), $controller->reset($r, self::ID, 'en'),
            $controller->showAppearance($r, 'en'), $controller->updateAppearance($r, 'en'),
            $controller->resetAppearance($r, 'en'),
            $controller->preview($r, self::ID, 'en'), $controller->previewAppearance($r, 'en'),
            $controller->testSend($r, self::ID, 'en'), $controller->testSendAppearance($r, 'en'),
        ] as $response) {
            self::assertSame($status, $response->getStatusCode());
        }
    }

    public function testAlertsValidateStoredGlobalOverridesWithoutExposingContentOrWriting(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['list']);
        foreach ([$store, $appearance] as $repo) {
            foreach (['save', 'delete', 'replaceIfCurrent'] as $method) {
                $repo->expects(self::never())->method($method);
            }
        }
        $invalid = new MailCustomization(text: 'private draft without action');
        $store->method('find')->willReturnCallback(static fn (string $id, string $locale) =>
            $id === self::ID ? $invalid : null);
        $appearance->method('find')->willReturnCallback(static fn (string $locale) =>
            $locale === 'en' ? new MailAppearance(accentColor: 'invalid') : null);
        $response = $controller->alerts(self::request());
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['data' => [
            ['kind' => 'template', 'id' => self::ID, 'locale' => 'en'],
            ['kind' => 'appearance', 'locale' => 'en'],
        ]], self::body($response));
    }

    public function testAlertsIgnoreValidAndAbsentOverrides(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['list']);
        $store->method('find')->willReturnCallback(static fn (string $id, string $locale) =>
            $id === self::ID ? new MailCustomization(subject: 'Valid') : null);
        $appearance->method('find')->willReturnCallback(static fn (string $locale) =>
            $locale === 'en' ? new MailAppearance(accentColor: '#112233') : null);
        self::assertSame(['data' => []], self::body($controller->alerts(self::request())));
    }

    public static function denials(): iterable
    {
        yield [401];
        yield [403];
    }

    public function testValidatedEditRejectsInvalidUnknownAndLegacyTemplates(): void
    {
        [$controller, $store] = $this->fixture(['templates:edit', 'templates:reset']);
        $store->method('snapshot')->willReturn(['value' => null, 'revision' => null]);
        $store->expects(self::once())->method('replaceIfCurrent')->with(self::ID, 'en', null, new MailCustomization('Custom', null, '{{ resetUrl }}'));
        $valid = self::write(['subject' => 'Custom', 'html' => null, 'text' => '{{ resetUrl }}']);
        self::assertSame(200, $controller->update($valid, self::ID, 'en')->getStatusCode());
        self::assertSame(404, $controller->update($valid, self::ID, 'fr')->getStatusCode());
        self::assertSame(404, $controller->update($valid, 'unknown.mail', 'en')->getStatusCode());
        self::assertSame(409, $controller->update($valid, 'legacy.notice', 'en')->getStatusCode());
        self::assertSame(400, $controller->update(self::request(['subject' => 'x']), self::ID, 'en')->getStatusCode());
        self::assertSame(415, $controller->update(self::request([], 'text/plain'), self::ID, 'en')->getStatusCode());
        $bad = self::write(['subject' => 'x', 'html' => null, 'text' => 'Missing']);
        $response = $controller->update($bad, self::ID, 'en');
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('missing_required_variable', self::body($response)['error']['code']);
    }

    public function testEditPermissionCannotClearAnExistingOverrideWithoutResetPermission(): void
    {
        [$controller, $store] = $this->fixture(['templates:edit']);
        $store->method('snapshot')->willReturn(['value' => new MailCustomization('Existing'), 'revision' => self::REVISION]);
        $store->expects(self::never())->method('replaceIfCurrent');
        $store->expects(self::never())->method('save');
        $store->expects(self::never())->method('delete');
        $request = self::write(['subject' => null, 'html' => null, 'text' => null], self::REVISION);
        self::assertSame(403, $controller->update($request, self::ID, 'en')->getStatusCode());
        self::assertSame(403, $controller->reset($request, self::ID, 'en')->getStatusCode());
    }

    public function testResetPermissionCannotEditAndCanRestore(): void
    {
        [$controller, $store] = $this->fixture(['templates:reset']);
        $store->expects(self::once())->method('replaceIfCurrent')->with(self::ID, 'en', self::REVISION, new MailCustomization());
        $store->expects(self::never())->method('delete');
        $store->expects(self::never())->method('save');
        self::assertSame(403, $controller->update(self::request(), self::ID, 'en')->getStatusCode());
        self::assertSame(200, $controller->reset(self::write([], self::REVISION), self::ID, 'en')->getStatusCode());
    }

    public function testAppearancePermissionIsSeparateAndFallbackIsExplicit(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['list', 'appearance:edit']);
        $store->expects(self::never())->method('save');
        $value = new MailAppearance(accentColor: '#123456');
        $appearance->method('find')->willReturnCallback(static fn (string $locale) => $locale === 'en' ? $value : null);
        $appearance->method('snapshot')->with('fr')->willReturn(['value' => null, 'revision' => null]);
        $calls = 0;
        $appearance->expects(self::exactly(2))->method('replaceIfCurrent')->willReturnCallback(static function (string $locale, ?string $revision, MailAppearance $draft) use (&$calls, $value): void {
            self::assertSame('fr', $locale);
            self::assertSame($calls === 0 ? null : self::REVISION, $revision);
            self::assertEquals($calls === 0 ? $value : new MailAppearance(), $draft);
            ++$calls;
        });
        $detail = self::body($controller->showAppearance(self::request(), 'fr'))['data'];
        self::assertTrue($detail['inherited']);
        self::assertSame('#123456', $detail['effective']['accentColor']);
        self::assertSame(200, $controller->updateAppearance(self::write(get_object_vars($value)), 'fr')->getStatusCode());
        self::assertSame(200, $controller->resetAppearance(self::write([], self::REVISION), 'fr')->getStatusCode());
        self::assertSame(404, $controller->updateAppearance(self::request(get_object_vars($value)), 'de')->getStatusCode());
        self::assertSame(403, $controller->update(self::request(), self::ID, 'en')->getStatusCode());
    }

    public function testPreviewIsStrictSyntheticAndNeverWrites(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['list', 'templates:edit', 'appearance:edit']);
        foreach ([$store, $appearance] as $repo) {
            $repo->expects(self::never())->method('save');
            $repo->expects(self::never())->method('delete');
        }
        $store->expects(self::never())->method('find');
        $appearance->method('find')->willReturn(new MailAppearance(accentColor: '#112233'));
        $request = self::request(['subject' => 'Draft', 'html' => '<a href="{{ resetUrl }}" data-mail-button="true">Reset</a>', 'text' => null]);
        $response = $controller->preview($request, self::ID, 'en');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $mail = self::body($response)['data'];
        self::assertSame('Draft', $mail['subject']);
        self::assertStringContainsString('https://example.invalid/mail-preview', $mail['html']);
        self::assertStringContainsString('background-color:#112233', $mail['html']);
        self::assertSame('https://example.invalid/mail-preview', $mail['text']);
        $invalid = self::request(['subject' => null, 'html' => '<p>Missing</p>', 'text' => null]);
        self::assertSame(422, $controller->preview($invalid, self::ID, 'en')->getStatusCode());
        self::assertSame(409, $controller->preview($request, 'legacy.notice', 'en')->getStatusCode());
        $look = $controller->previewAppearance(self::request(get_object_vars(new MailAppearance(accentColor: '#FFFFFF'))), 'fr');
        self::assertSame(200, $look->getStatusCode());
        self::assertSame('Exemple de message', self::body($look)['data']['subject']);
        self::assertStringContainsString('background-color:#FFFFFF;color:#000000', self::body($look)['data']['html']);
    }

    public function testReadOnlyUserCannotSubmitPreviewDrafts(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['list']);
        $store->expects(self::never())->method('find');
        $appearance->expects(self::never())->method('find');
        self::assertSame(403, $controller->preview(self::request(), self::ID, 'en')->getStatusCode());
        self::assertSame(403, $controller->previewAppearance(self::request(), 'en')->getStatusCode());
    }

    public function testTestSendRequiresDedicatedPermissionAndStrictPayload(): void
    {
        $draft = ['subject' => 'Draft', 'html' => null, 'text' => null];
        [$noGrant, $store, $appearance] = $this->fixture(['list', 'templates:edit']);
        $store->expects(self::never())->method('find');
        $appearance->expects(self::never())->method('find');
        self::assertSame(403, $noGrant->testSend(self::request($draft), self::ID, 'en')->getStatusCode());

        [$onlySend] = $this->fixture(['test:send']);
        self::assertSame(403, $onlySend->testSend(self::request($draft), self::ID, 'en')->getStatusCode());

        [$controller, $store, $appearance] = $this->fixture(['list', 'templates:edit', 'appearance:edit', 'test:send']);
        foreach ([$store, $appearance] as $repo) {
            $repo->expects(self::never())->method('save');
            $repo->expects(self::never())->method('delete');
        }
        self::assertFalse(self::body($controller->list(self::request()))['testSendAvailable']);
        self::assertSame(400, $controller->testSend(self::request($draft + ['recipient' => 'other@example.test']), self::ID, 'en')->getStatusCode());
        self::assertSame(422, $controller->testSend(self::request(['subject' => null, 'html' => '<p>Missing</p>', 'text' => null]), self::ID, 'en')->getStatusCode());
        $response = $controller->testSend(self::request($draft), self::ID, 'en');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('test_recipient_unavailable', self::body($response)['error']['code']);
        self::assertSame(409, $controller->testSendAppearance(self::request(get_object_vars(new MailAppearance())), 'en')->getStatusCode());
    }

    public function testMissingOrMalformedRevisionIsRejectedAndStaleDraftIsPreserved(): void
    {
        [$controller, $store] = $this->fixture(['templates:edit']);
        $store->method('snapshot')->willReturn(['value' => new MailCustomization('Existing'), 'revision' => self::REVISION]);
        $store->expects(self::never())->method('replaceIfCurrent');
        $draft = ['subject' => 'Draft', 'html' => null, 'text' => null];
        self::assertSame(400, $controller->update(self::request($draft), self::ID, 'en')->getStatusCode());
        self::assertSame(400, $controller->update(self::write($draft, '*'), self::ID, 'en')->getStatusCode());
        $response = $controller->update(self::write($draft), self::ID, 'en');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('revision_conflict', self::body($response)['error']['code']);
    }

    public function testConcurrentWriteAfterResetAclCheckIsRejectedBySameRevisionCas(): void
    {
        [$controller, $store] = $this->fixture(['templates:edit']);
        $store->method('snapshot')->willReturn(['value' => new MailCustomization('Existing'), 'revision' => self::REVISION]);
        $draft = new MailCustomization('Draft');
        $store->expects(self::once())->method('replaceIfCurrent')->with(self::ID, 'en', self::REVISION, $draft)
            ->willThrowException(new MailRevisionConflict());
        $response = $controller->update(self::write(get_object_vars($draft), self::REVISION), self::ID, 'en');
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('revision_conflict', self::body($response)['error']['code']);
    }

    public function testStaleTemplateAndAppearanceResetReportConflict(): void
    {
        [$controller, $store, $appearance] = $this->fixture(['templates:reset', 'appearance:edit']);
        $store->expects(self::once())->method('replaceIfCurrent')->with(self::ID, 'en', self::REVISION, new MailCustomization())->willThrowException(new MailRevisionConflict());
        $appearance->expects(self::exactly(2))->method('replaceIfCurrent')->willThrowException(new MailRevisionConflict());
        self::assertSame(409, $controller->reset(self::write([], self::REVISION), self::ID, 'en')->getStatusCode());
        self::assertSame(409, $controller->resetAppearance(self::write([], self::REVISION), 'en')->getStatusCode());
        self::assertSame(409, $controller->updateAppearance(self::write(get_object_vars(new MailAppearance(accentColor: '#112233')), self::REVISION), 'en')->getStatusCode());
    }
}
