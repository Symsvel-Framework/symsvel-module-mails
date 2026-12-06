<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/**
 * Deterministic catalog, not a discovery of running services.
 *
 * The built-ins are known named Symfony transports configured in Back.
 * Optional installed modules may declare additional transport IDs via tags.
 * Listing a transport does NOT imply a reachable server or valid credentials.
 */
final class MailTransportCatalog
{
    /** @var array<string, string> */
    private array $choices = [
        'smtp' => 'SMTP personnalisé (MAILER_DSN)',
        'mailpit' => 'Mailpit (local)',
        'mailhog' => 'MailHog (local)',
        'smtp4dev' => 'smtp4dev (local)',
        'mailtrap' => 'Mailtrap (sandbox SMTP)',
    ];

    private const DEVELOPMENT_ONLY = ['mailpit', 'mailhog', 'smtp4dev', 'mailtrap'];
    /** @var array<string, true> */
    private array $developmentOnly = [];

    /** @param iterable<MailTransportProviderInterface> $providers */
    public function __construct(iterable $providers = [], private readonly string $environment = 'dev')
    {
        $this->developmentOnly = array_fill_keys(self::DEVELOPMENT_ONLY, true);
        foreach ($providers as $provider) {
            $declared = [];
            foreach ($provider->transports() as $id => $label) {
                if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,99}$/D', $id)
                    || !is_string($label) || trim($label) === '' || strlen($label) > 150
                    || isset($this->choices[$id])) {
                    throw new \LogicException('Invalid or duplicate named mail transport.');
                }
                $this->choices[$id] = $label;
                $declared[$id] = true;
            }
            if ($provider instanceof DevelopmentMailTransportProviderInterface) {
                foreach ($provider->developmentOnlyTransports() as $id) {
                    if (!is_string($id) || !isset($declared[$id])) {
                        throw new \LogicException('Invalid development-only transport declaration.');
                    }
                    $this->developmentOnly[$id] = true;
                }
            }
        }
    }

    /** @return array<string, string> */
    public function choices(): array
    {
        return $this->environment === 'dev' ? $this->choices : array_diff_key($this->choices, $this->developmentOnly);
    }

    public function has(string $id): bool
    {
        return $this->isRegistered($id) && ($this->environment === 'dev' || !isset($this->developmentOnly[$id]));
    }

    /** Registration is not runtime admission (for stored domain-rule syntax). */
    public function isRegistered(string $id): bool
    {
        return array_key_exists($id, $this->choices);
    }
}
