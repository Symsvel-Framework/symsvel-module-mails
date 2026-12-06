<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Permission\MailsPermissionProvider;

final class MailsTranslationContractTest extends TestCase
{
    public function testNativeDictionariesCoverAclDefinitionsAndMachineErrors(): void
    {
        $dictionaries = [];
        foreach (['fr', 'en'] as $locale) {
            $source = file_get_contents(dirname(__DIR__, 3).'/bo/src/lib/translations/'.$locale.'.ts');
            self::assertIsString($source);
            self::assertMatchesRegularExpression('/^export default \{.*\} as const;\s*$/s', $source);
            $dictionaries[$locale] = json_decode(substr(trim($source), strlen('export default '), -strlen(' as const;')), true, 32, JSON_THROW_ON_ERROR);
        }
        self::assertSame(array_keys($dictionaries['en']), array_keys($dictionaries['fr']));
        self::assertSame(array_keys($dictionaries['en']['errors']), array_keys($dictionaries['fr']['errors']));
        self::assertSame(array_keys($dictionaries['en']['permissions']), array_keys($dictionaries['fr']['permissions']));
        foreach ((new \SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider())->definitions() as $setting) {
            foreach ($dictionaries as $dictionary) {
                $metadata = $dictionary['settingMetadata']['parameters'][$setting->key];
                self::assertNotEmpty($metadata['label']);
                self::assertNotEmpty($metadata['description']);
                foreach ($setting->choices as $value => $label) {
                    self::assertNotEmpty($metadata['choices'][$value]);
                }
            }
        }
        foreach ((new MailsPermissionProvider())->permissions() as $permission) {
            self::assertFalse($permission->technical);
            $key = str_replace('bo.mails.permissions.', '', $permission->label);
            foreach ($dictionaries as $dictionary) {
                self::assertNotEmpty($dictionary['permissions'][$key]);
            }
        }
        foreach (['invalid_request','unauthorized','forbidden','not_found','unsupported_media_type','template_not_editable','unknown_locale','invalid_content','invalid_placeholder','unknown_variable','invalid_variable_value','missing_required_variable','invalid_subject','invalid_url','invalid_html','invalid_html_element','invalid_html_attribute','empty_link','invalid_color','logo_requires_alt','invalid_logo_url','invalid_logo_alt','appearance_requires_both_formats','native_document_layout','test_recipient_unavailable','test_rate_limited','test_transport_failed','test_configuration_invalid','revision_conflict'] as $code) {
            foreach ($dictionaries as $dictionary) {
                self::assertNotEmpty($dictionary['errors'][$code]);
            }
        }
    }

    public function testSymfonyMailCataloguesHaveMatchingNonEmptyTranslations(): void
    {
        $en = require dirname(__DIR__, 2).'/translations/mails.en.php';
        $fr = require dirname(__DIR__, 2).'/translations/mails.fr.php';
        self::assertSame(array_keys($en), array_keys($fr));
        foreach (['preview.subject', 'preview.body', 'preview.link', 'test.subject', 'sender_verification.subject', 'sender_verification.intro', 'sender_verification.expiry', 'sender_verification.ignore', 'preview.variable', 'smtp_test.subject', 'smtp_test.body'] as $key) {
            self::assertNotEmpty($en[$key]);
            self::assertNotEmpty($fr[$key]);
        }
        self::assertStringContainsString('%subject%', $en['test.subject']);
        self::assertStringContainsString('%subject%', $fr['test.subject']);
    }
}
