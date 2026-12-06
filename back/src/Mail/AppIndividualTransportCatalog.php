<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use Symfony\Contracts\Translation\TranslatorInterface;

/** Explicit opt-in providers, intersected with the current platform environment policy. */
final class AppIndividualTransportCatalog
{
    /** @var array<string,AppIndividualTransportProviderInterface> */
    private array $providers = [];
    /** @var array<string,array<string,array{label:string,type:string}>> */
    private array $fields = [];

    /** @param iterable<AppIndividualTransportProviderInterface> $providers */
    public function __construct(private readonly MailTransportCatalog $platform, MailSender $sender,
        private readonly TranslatorInterface $translator, iterable $providers = [])
    {
        foreach (AppDevelopmentTransportProvider::IDS as $id) {
            if ($platform->has($id)) $this->register(new AppDevelopmentTransportProvider($id, $sender));
        }
        foreach ($providers as $provider) {
            if (in_array($provider->id(), AppDevelopmentTransportProvider::IDS, true)) {
                throw new \LogicException('Reserved development transport.');
            }
            $this->register($provider);
        }
    }

    private function register(AppIndividualTransportProviderInterface $provider): void
    {
        $id = $provider->id();
        if (in_array($id, ['smtp', 'default'], true) || !$this->platform->isRegistered($id) || isset($this->providers[$id])
            || !preg_match('/^[a-z][a-z0-9_-]{0,99}$/D', $id)
            || !$this->validLabel($provider->labelKey())) {
            throw new \LogicException('Invalid or duplicate individual transport declaration.');
        }
        $fields = $provider->fields();
        if (count($fields) > 16) throw new \LogicException('Too many individual transport fields.');
        foreach ($fields as $key => $field) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key)
                || !is_array($field) || array_keys($field) !== ['label', 'type']
                || !is_string($field['label']) || !$this->validLabel($field['label'])
                || !in_array($field['type'], ['text', 'password'], true)) {
                throw new \LogicException('Invalid individual transport field.');
            }
        }
        $this->providers[$id] = $provider;
        $this->fields[$id] = $fields;
    }

    private function validLabel(string $key): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{0,149}$/D', $key) === 1;
    }

    /** Additional choices beyond native SMTP and inherited transport. No credentials. */
    public function describe(string $locale): array
    {
        $locale = $locale === 'fr' ? 'fr' : 'en';
        $result = [];
        foreach ($this->providers as $id => $provider) {
            if (!$this->platform->has($id)) continue;
            $fields = [];
            foreach ($this->fields[$id] as $key => $field) {
                $fields[] = ['key' => $key, 'label' => $this->translator->trans($field['label'], [], 'mails', $locale), 'type' => $field['type']];
            }
            $result[] = ['id' => $id, 'label' => $this->translator->trans($provider->labelKey(), [], 'mails', $locale), 'fields' => $fields];
        }
        return $result;
    }

    /** Enforce availability and validate the complete exact field set on save, test and delivery. */
    public function requireProvider(#[\SensitiveParameter] AppProviderConfiguration $configuration): AppIndividualTransportProviderInterface
    {
        $id = $configuration->provider;
        if (!$this->platform->has($id) || !isset($this->providers[$id])) {
            throw new MailTestSendException('individual_transport_unavailable', 409);
        }
        $parameters = $configuration->parameters();
        $keys = array_keys($this->fields[$id]);
        if (count($keys) !== count($parameters) || array_diff(array_keys($parameters), $keys) !== []) {
            throw new MailTestSendException('invalid_individual_transport', 422);
        }
        try {
            $this->providers[$id]->validate($parameters);
        } catch (\Throwable) {
            // Provider diagnostics may contain credentials. Never chain.
            throw new MailTestSendException('invalid_individual_transport', 422);
        }
        return $this->providers[$id];
    }

    public function send(#[\SensitiveParameter] AppProviderConfiguration $configuration, RenderedMail $mail, string $recipient, MailSenderIdentity $identity): void
    {
        $provider = $this->requireProvider($configuration);
        try {
            $provider->send($configuration->parameters(), $mail, $recipient, $identity);
        } catch (\Throwable) {
            throw new MailTestSendException('test_transport_failed', 503);
        }
    }
}
