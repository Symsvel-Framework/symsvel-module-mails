<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AppMailTranslationContractTest extends TestCase
{
    public function testAppMachineErrorsHaveBilingualTranslations(): void
    {
        $dictionaries = [];
        foreach (['en', 'fr'] as $locale) {
            $source = trim(file_get_contents(dirname(__DIR__, 3).'/app/src/lib/translations/'.$locale.'.ts'));
            self::assertMatchesRegularExpression('/^export default \{.*\} as const;$/s', $source);
            $dictionaries[$locale] = json_decode(substr($source, strlen('export default '), -strlen(' as const;')), true, 32, JSON_THROW_ON_ERROR);
        }
        self::assertSame(array_keys($dictionaries['en']['errors']), array_keys($dictionaries['fr']['errors']));
        self::assertSame(array_keys($dictionaries['en']), array_keys($dictionaries['fr']));
        foreach (['transportChoice', 'platformTransportDefault', 'individualSmtp', 'providerUnavailable', 'providerIntro', 'providerSecretHint', 'providerSaved', 'providerTest', 'providerTestAccepted', 'profileHeading', 'profileIntro', 'profileSections', 'operationPending', 'sendTest', 'confirmTestSend', 'testAccepted', 'transport', 'smtpIntro', 'smtpHost', 'smtpPort', 'smtpImplicitTls', 'smtpStartTls', 'smtpUsername', 'smtpPassword', 'smtpPasswordHint', 'smtpSaved', 'smtpStored', 'smtpAbsent', 'smtpUnreadable', 'confirmSmtpReset', 'smtpRefreshRequired', 'smtpTest', 'smtpActivate', 'smtpDeactivate', 'smtpActive', 'smtpQualified', 'smtpStale', 'confirmSmtpTest', 'confirmSmtpActivate', 'confirmSmtpDeactivate', 'smtpTestAccepted', 'smtpActivated', 'smtpDeactivated'] as $key) {
            foreach ($dictionaries as $dictionary) {
                self::assertNotEmpty($dictionary[$key]);
            }
        }
        foreach (['sender', 'senderIntro', 'senderEmail', 'senderName', 'verified', 'unverified', 'verify',
            'verificationCode', 'confirmVerification', 'save', 'reset', 'refresh', 'refreshRequired',
            'verificationRequestFailed', 'platformTransport', 'customTransportAllowed'] as $key) {
            foreach ($dictionaries as $dictionary) {
                self::assertNotEmpty($dictionary[$key]);
            }
        }
        foreach (['unauthorized', 'invalid_request', 'unsupported_media_type', 'not_found', 'unknown_locale',
            'revision_conflict', 'invalid_sender', 'app_customization_disabled', 'app_custom_transport_disabled',
            'sender_address_required', 'sender_verification_rate_limited', 'sender_verification_delivery_failed',
            'sender_verification_configuration_invalid', 'sender_verification_invalid', 'missing_required_variable',
            'invalid_html_element', 'sender_not_authorized', 'sender_domain_not_authorized',
            'test_recipient_unavailable', 'test_rate_limited', 'test_transport_failed', 'test_configuration_invalid', 'invalid_smtp_configuration', 'invalid_individual_transport', 'individual_transport_unavailable', 'smtp_configuration_unreadable', 'smtp_dns_failed', 'smtp_destination_denied', 'smtp_delivery_failed', 'smtp_configuration_required', 'smtp_test_required', 'app_mail_owner_ineligible'] as $code) {
            foreach ($dictionaries as $dictionary) {
                self::assertNotEmpty($dictionary['errors'][$code]);
            }
        }
    }
}
