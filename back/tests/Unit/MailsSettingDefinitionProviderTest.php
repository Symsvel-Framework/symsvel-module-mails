<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider;
use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;
use SymSvel\Module\Settings\Service\SettingInventory;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingRegistry;

final class MailsSettingDefinitionProviderTest extends TestCase
{
    public function testDeclaresSixNonBlockingPrivateSettings(): void
    {
        $provider = new MailsSettingDefinitionProvider();
        self::assertInstanceOf(SettingDefinitionProviderInterface::class, $provider);
        $definitions = iterator_to_array($provider->definitions());
        self::assertSame(['sender_email', 'sender_name', 'transport', 'app_customization_enabled', 'app_custom_transport_enabled', 'app_sender_domains'], array_map(
            static fn (SettingDefinition $definition): string => $definition->key,
            $definitions,
        ));
        self::assertSame(['email', 'string', 'choice', 'boolean', 'boolean', 'string'], array_map(
            static fn (SettingDefinition $definition): string => $definition->type,
            $definitions,
        ));
        self::assertSame(['smtp', 'mailpit', 'mailhog', 'smtp4dev', 'mailtrap'],
            array_keys($definitions[2]->choices));
        foreach ($definitions as $definition) {
            self::assertSame('mail', $definition->group);
            self::assertFalse($definition->public);
            self::assertFalse($definition->secret);
            self::assertFalse($definition->blocking);
            self::assertSame(in_array($definition->key, ['sender_email', 'transport', 'app_customization_enabled', 'app_custom_transport_enabled'], true), $definition->required);
        }
    }
    public function testRequiredSettingsHaveNonBlockingDefaultsForFeatureFlags(): void
    {
        $definitions = iterator_to_array((new MailsSettingDefinitionProvider())->definitions());
        self::assertSame(['sender_email', 'transport', 'app_customization_enabled', 'app_custom_transport_enabled'], array_values(array_map(
            static fn (SettingDefinition $setting): string => $setting->key,
            array_filter($definitions, static fn (SettingDefinition $setting): bool => $setting->required),
        )));
        self::assertFalse($definitions[0]->blocking);
        self::assertFalse($definitions[2]->blocking);
        foreach (array_slice($definitions, 3, 2) as $flag) {
            self::assertSame('0', $flag->defaultValue);
            self::assertTrue($flag->editable);
            self::assertFalse($flag->blocking);
        }
    }

    public function testRealProviderProducesCanonicalValueFreeMailsInventory(): void
    {
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new MailsSettingDefinitionProvider(), 'mails', new SettingKeyQualifier());
        $inventory = (new SettingInventory())->fromRegistry($registry);

        self::assertSame(['mails.sender_email', 'mails.sender_name', 'mails.transport', 'mails.app_customization_enabled', 'mails.app_custom_transport_enabled', 'mails.app_sender_domains'], array_map(
            static fn (SettingDefinition $definition): string => $definition->key,
            $registry->all(),
        ));
        // SettingInventory sorts its canonical projection, unlike the registry.
        self::assertSame(['app_custom_transport_enabled', 'app_customization_enabled', 'app_sender_domains', 'sender_email', 'sender_name', 'transport'], array_keys($inventory['modules']['mails']));
        foreach (['app_customization_enabled', 'app_custom_transport_enabled'] as $key) {
            self::assertSame('boolean', $inventory['modules']['mails'][$key]['type']);
            self::assertTrue($inventory['modules']['mails'][$key]['has_default']);
            self::assertArrayNotHasKey('defaultValue', $inventory['modules']['mails'][$key]);
        }
        self::assertSame('email', $inventory['modules']['mails']['sender_email']['type']);
        self::assertSame('choice', $inventory['modules']['mails']['transport']['type']);
        self::assertArrayHasKey('mailpit', $inventory['modules']['mails']['transport']['choices']);
        foreach ($inventory['modules']['mails'] as $metadata) {
            self::assertArrayNotHasKey('value', $metadata);
            self::assertFalse($metadata['secret']);
        }
    }

}
