<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

use SymSvel\Module\Mails\Repository\AppMailPreferencesRepository;
use SymSvel\Module\Settings\Service\SettingManager;

/** Shared current-From policy for SMTP qualification, selection and future business admission. */
final readonly class AppMailIndividualSenderResolver
{
    public function __construct(
        private AppMailPreferencesRepository $preferences,
        private AppMailSenderProof $proof,
        private SettingManager $settings,
    ) {}

    /** @return array{string, MailSenderIdentity} Must run inside the guarded owner transaction. */
    public function resolve(int $ownerId): array
    {
        $sender = $this->preferences->sender($ownerId);
        $email = $sender['value']?->email;
        $global = $this->settings->currentValues(['mails.sender_email'], true)['mails.sender_email'] ?? '';
        if ($email === null || $sender['revision'] === null || strcasecmp($email, $global) === 0
            || !$this->proof->isVerified($ownerId, $email)) {
            throw new MailTestSendException('sender_not_authorized', 409);
        }
        return [$sender['revision'], new MailSenderIdentity($email, $sender['value']->name ?? '')];
    }
}
