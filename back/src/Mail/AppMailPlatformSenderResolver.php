<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Settings\Service\SettingManager;

/** Resolve only inside the account/settings transaction. No network probe or send. */
final readonly class AppMailPlatformSenderResolver
{
    public const DOMAINS_KEY = 'mails.app_sender_domains';
    public const KEYS = ['mails.sender_email', 'mails.sender_name', 'mails.transport', self::DOMAINS_KEY];

    public function __construct(
        private SettingManager $settings,
        private MailTransportCatalog $transports,
        private AppMailPreferencesRepository $preferences,
        private AppMailSenderProof $proof,
    ) {}

    public function resolve(int $ownerId): AppMailPlatformSender
    {
        // Locked, synchronized settings rows are mandatory.
        $values = $this->settings->currentValues(self::KEYS, true);
        $transport = $values['mails.transport'] ?? '';
        $global = $values['mails.sender_email'] ?? '';
        if (!$this->transports->has($transport) || filter_var($global, FILTER_VALIDATE_EMAIL) === false) {
            throw new AppMailAccessDenied('platform_sender_unconfigured');
        }
        $draft = $this->preferences->sender($ownerId)['value'];
        if ($draft?->email === null) {
            return new AppMailPlatformSender(new MailSenderIdentity($global, $draft?->name ?? $values['mails.sender_name'] ?? ''), $transport);
        }
        // Platform's own reserved mailbox may not be claimed as a custom From.
        if (strcasecmp($draft->email, $global) === 0 || !$this->proof->isVerified($ownerId, $draft->email)) {
            throw new AppMailAccessDenied('sender_not_authorized');
        }
        $domain = strtolower(substr($draft->email, strrpos($draft->email, '@') + 1));
        if (!$this->domainAllowed($values[self::DOMAINS_KEY] ?? '', $transport, $domain)) {
            throw new AppMailAccessDenied('sender_domain_not_authorized');
        }

        return new AppMailPlatformSender(new MailSenderIdentity($draft->email, $draft->name ?? ''), $transport);
    }

    private function domainAllowed(string $rules, string $transport, string $domain): bool
    {
        if (trim($rules) === '' || strlen($rules) > 4096) {
            return false;
        }
        $allowed = false;
        foreach (explode(',', $rules) as $entry) {
            $parts = explode(':', trim($entry));
            if (count($parts) !== 2) {
                return false;
            }
            [$id, $host] = $parts;
            $host = strtolower($host);
            // Exact host only: no wildcard, implicit subdomain or trailing dot.
            if (!$this->transports->isRegistered($id) || !str_contains($host, '.') || str_ends_with($host, '.')
                || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return false;
            }
            $allowed = $allowed || ($id === $transport && $host === $domain);
        }
        return $allowed;
    }
}
