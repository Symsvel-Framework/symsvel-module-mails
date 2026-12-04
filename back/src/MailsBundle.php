<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use SymSvel\Module\Mails\Service\MailsSettingDefinitionProvider;
use SymSvel\Module\Mails\Mail\MailTemplateRegistry;
use SymSvel\Module\Mails\Mail\RegisteredMailRenderer;
use SymSvel\Module\Mails\Mail\MailSender;
use SymSvel\Module\Mails\Mail\ConfiguredMailSender;
use SymSvel\Module\Mails\Mail\MailTransportCatalog;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailCustomizationRenderer;
use SymSvel\Module\Mails\Mail\MailCustomizationManager;
use SymSvel\Module\Mails\Repository\DoctrineMailCustomizationRepository;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;
use SymSvel\Module\Mails\Mail\MailAppearanceRenderer;
use SymSvel\Module\Mails\Mail\MailAppearanceManager;
use SymSvel\Module\Mails\Repository\DoctrineMailAppearanceRepository;
use SymSvel\Module\Mails\Controller\BoMailsController;
use SymSvel\Module\Mails\Permission\MailsPermissionProvider;
use SymSvel\Module\Mails\Mail\MailTestSender;
use Symfony\Component\DependencyInjection\Reference;

final class MailsBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->extension('framework', ['translator' => ['paths' => [dirname(__DIR__).'/translations']]]);
        $container->extension('framework', [
            'rate_limiter' => [
                'mails_sender_verify_account' => [
                    'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour', 'lock_factory' => 'lock.factory',
                ],
                'mails_sender_verify_address' => [
                    'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour', 'lock_factory' => 'lock.factory',
                ],
                'mails_sender_verify_platform' => [
                    'policy' => 'sliding_window', 'limit' => 100, 'interval' => '1 hour', 'lock_factory' => 'lock.factory',
                ],
                'mails_app_test_account' => [
                    'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 minute', 'lock_factory' => 'lock.factory',
                ],
                'mails_app_test_platform' => [
                    'policy' => 'sliding_window', 'limit' => 100, 'interval' => '1 hour', 'lock_factory' => 'lock.factory',
                ],
                'mails_test_send' => [
                    'policy' => 'sliding_window',
                    'limit' => 3,
                    'interval' => '1 minute',
                    'lock_factory' => 'lock.factory',
                ],
            ],
        ]);
        $container->extension('doctrine', [
            'orm' => [
                'mappings' => [
                    'SymSvelMails' => [
                        'type' => 'attribute',
                        'is_bundle' => false,
                        'dir' => __DIR__.'/Entity',
                        'prefix' => 'SymSvel\\Module\\Mails\\Entity',
                        'alias' => 'SymSvelMails',
                    ],
                ],
            ],
        ]);
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailSenderProof::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailTemplateCatalog::class)->setAutowired(true)
            ->setArgument('$providers', new TaggedIteratorArgument('symsvel.mails.app_template_access_provider'));
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailPreferences::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Repository\AppMailTransportRepository::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailIndividualSenderResolver::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailTransportPreferences::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Controller\AppMailTransportController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(\SymSvel\Module\Mails\Mail\NativeAppSmtpDnsResolver::class);
        $builder->setAlias(\SymSvel\Module\Mails\Mail\AppSmtpDnsResolver::class, \SymSvel\Module\Mails\Mail\NativeAppSmtpDnsResolver::class);
        $builder->setParameter('env(SYMSVEL_APP_SMTP_DESTINATIONS)', '');
        $builder->register(\SymSvel\Module\Mails\Mail\AppSmtpDestinationPolicy::class)
            ->setArgument('$rules', '%env(SYMSVEL_APP_SMTP_DESTINATIONS)%');
        $builder->register(\SymSvel\Module\Mails\Mail\AppSmtpDestinationResolver::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppSmtpTransportFactory::class);
        $builder->register(\SymSvel\Module\Mails\Mail\AppSmtpDelivery::class)->setAutowired(true);
        $builder->setAlias(\SymSvel\Module\Mails\Mail\AppSmtpDeliveryInterface::class, \SymSvel\Module\Mails\Mail\AppSmtpDelivery::class);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailTransportTest::class)->setAutowired(true)
            ->setArgument('$accountLimiter', new Reference('limiter.mails_app_test_account'))
            ->setArgument('$platformLimiter', new Reference('limiter.mails_app_test_platform'));
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailPlatformSenderResolver::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailDeliveryResolver::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailDelivery::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppContextMailSender::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailVerificationService::class)->setAutowired(true)
            ->setArgument('$accountLimiter', new Reference('limiter.mails_sender_verify_account'))
            ->setArgument('$addressLimiter', new Reference('limiter.mails_sender_verify_address'))
            ->setArgument('$platformLimiter', new Reference('limiter.mails_sender_verify_platform'));
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailTestSender::class)->setAutowired(true)
            ->setArgument('$accountLimiter', new Reference('limiter.mails_app_test_account'))
            ->setArgument('$platformLimiter', new Reference('limiter.mails_app_test_platform'));
        $builder->register(MailTestSender::class)->setAutowired(true)
            ->setArgument('$providers', new TaggedIteratorArgument('symsvel.mails.test_recipient_provider'))
            ->setArgument('$limiter', new Reference('limiter.mails_test_send'));
        $builder->register(MailsPermissionProvider::class)->addTag('symsvel.acls.permission_provider');
        $builder->register(BoMailsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(\SymSvel\Module\Mails\Controller\AppMailsController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(MailCustomizationRenderer::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Repository\AppMailPreferencesRepository::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Repository\AppMailSenderVerification::class)
            ->setArgument('$db', new Reference('doctrine.dbal.default_connection'));
        $builder->register(\SymSvel\Module\Mails\Mail\AppMailWriteGuard::class)->setAutowired(true)
            ->setArgument('$accounts', new TaggedIteratorArgument('symsvel.mails.app_account_lock'))
            ->setArgument('$connection', new Reference('doctrine.dbal.default_connection'));
        // Auth and GDPR depend on Mails; optional adapters avoid a reverse Composer dependency.
        // Do not admit native App customization without its account erasure contract.
        if (interface_exists(\SymSvel\Module\Gdpr\Retention\AccountErasureContributor::class)) {
            $builder->register(\SymSvel\Module\Mails\Integration\GdprMailErasureContributor::class)
                ->setAutowired(true)->addTag('symsvel.gdpr.account_erasure_contributor');
            if (class_exists(\SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver::class)
                && interface_exists(\SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus::class)
                && interface_exists(\SymSvel\Module\Auth\Identity\ContextOwnedIdentity::class)) {
                $builder->register(\SymSvel\Module\Mails\Integration\AuthAppMailIdentity::class)
                    ->setAutowired(true)
                    ->setArgument('$providers', new TaggedIteratorArgument('symsvel.auth.identity_provider'))
                    ->addTag('symsvel.mails.app_account_lock');
            }
        }
        if (class_exists(\SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity::class)) {
            $builder->register(\SymSvel\Module\Mails\Integration\AuthBoMailTestRecipient::class)
                ->setAutowired(true)->addTag('symsvel.mails.test_recipient_provider');
            $builder->register(\SymSvel\Module\Mails\Integration\AuthAppVerifiedMailbox::class)->setAutowired(true);
            $builder->setAlias(\SymSvel\Module\Mails\Mail\AppVerifiedMailbox::class, \SymSvel\Module\Mails\Integration\AuthAppVerifiedMailbox::class);
        }
        $builder->register(DoctrineMailAppearanceRepository::class)->setAutowired(true);
        $builder->setAlias(MailAppearanceRepositoryInterface::class, DoctrineMailAppearanceRepository::class);
        $builder->register(MailAppearanceRenderer::class)->setAutowired(true);
        $builder->register(\SymSvel\Module\Mails\Mail\MailAppearancePreview::class)->setAutowired(true);
        $builder->register(MailAppearanceManager::class)->setAutowired(true);
        $builder->register(MailCustomizationManager::class)->setAutowired(true);
        $builder->register(DoctrineMailCustomizationRepository::class)->setAutowired(true);
        $builder->setAlias(MailCustomizationRepositoryInterface::class, DoctrineMailCustomizationRepository::class);
        $builder->register(MailTransportCatalog::class, MailTransportCatalog::class)
            ->setArgument('$providers', new TaggedIteratorArgument('symsvel.mails.transport_provider'))
            ->setArgument('$environment', '%kernel.environment%');
        $builder->register(\SymSvel\Module\Mails\Mail\AppIndividualTransportCatalog::class)
            ->setAutowired(true)
            ->setArgument('$providers', new TaggedIteratorArgument('symsvel.mails.individual_transport_provider'));
        $builder->register(MailsSettingDefinitionProvider::class, MailsSettingDefinitionProvider::class)
            ->setAutowired(true)
            ->setAutoconfigured(true)
            ->addTag('symsvel.settings.definition_provider');
        $builder->register(MailTemplateRegistry::class, MailTemplateRegistry::class)
            ->setAutowired(true);
        $builder->register(RegisteredMailRenderer::class, RegisteredMailRenderer::class)
            ->setAutowired(true);
        $builder->register(MailSender::class, MailSender::class)
            ->setAutowired(true);
        $builder->register(ConfiguredMailSender::class, ConfiguredMailSender::class)
            ->setAutowired(true);
    }
}
