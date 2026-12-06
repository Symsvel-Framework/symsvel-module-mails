<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\AppMailOwner;
use SymSvel\Module\Mails\Entity\MailAppearanceRecord;
use SymSvel\Module\Mails\Entity\MailCustomizationRecord;
use SymSvel\Module\Mails\Mail\AppMailSenderDraft;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailCustomization;

/**
 * Internal persistence only. Callers must establish and authorize the App owner,
 * validate editable content, and fence account lifecycle and settings changes.
 */
final readonly class AppMailPreferencesRepository
{
    private const TEMPLATES = 'symsvel_mails_app_customizations';
    private const APPEARANCE = 'symsvel_mails_app_appearance';
    private const SENDERS = 'symsvel_mails_app_senders';
    private const TRANSPORTS = 'symsvel_mails_app_transports';

    public function __construct(private EntityManagerInterface $entityManager) {}

    /** @return array{value: ?MailCustomization, revision: ?string} */
    public function template(int $ownerId, string $templateId, string $locale): array
    {
        $key = $this->templateKey($ownerId, $templateId, $locale);
        $row = $this->row(self::TEMPLATES, $key);
        return $row === false
            ? ['value' => null, 'revision' => null]
            : ['value' => new MailCustomization($row['subject'], $row['html'], $row['text']), 'revision' => $row['revision']];
    }

    public function replaceTemplate(int $ownerId, string $templateId, string $locale, ?string $revision, MailCustomization $value): void
    {
        $this->replace(self::TEMPLATES, $this->templateKey($ownerId, $templateId, $locale), $revision,
            $value->isEmpty() ? null : get_object_vars($value));
    }

    /** @return array{value: ?MailAppearance, revision: ?string} */
    public function appearance(int $ownerId, string $locale): array
    {
        $row = $this->row(self::APPEARANCE, $this->appearanceKey($ownerId, $locale));
        return $row === false
            ? ['value' => null, 'revision' => null]
            : ['value' => new MailAppearance($row['header_html'], $row['header_text'], $row['footer_html'], $row['footer_text'],
                $row['logo_url'], $row['logo_alt'], $row['accent_color'], $row['background_color']), 'revision' => $row['revision']];
    }

    public function replaceAppearance(int $ownerId, string $locale, ?string $revision, MailAppearance $value): void
    {
        $this->replace(self::APPEARANCE, $this->appearanceKey($ownerId, $locale), $revision, $value->isEmpty() ? null : [
            'header_html' => $value->headerHtml, 'header_text' => $value->headerText,
            'footer_html' => $value->footerHtml, 'footer_text' => $value->footerText,
            'logo_url' => $value->logoUrl, 'logo_alt' => $value->logoAlt,
            'accent_color' => $value->accentColor, 'background_color' => $value->backgroundColor,
        ]);
    }

    /** @return array{value: ?AppMailSenderDraft, revision: ?string} */
    public function sender(int $ownerId): array
    {
        $row = $this->row(self::SENDERS, ['owner_id' => AppMailOwner::id($ownerId)]);
        return $row === false
            ? ['value' => null, 'revision' => null]
            : ['value' => new AppMailSenderDraft($row['email'], $row['name']), 'revision' => $row['revision']];
    }

    public function replaceSender(int $ownerId, ?string $revision, AppMailSenderDraft $value): void
    {
        $key = ['owner_id' => AppMailOwner::id($ownerId)];
        // All sender changes pass through the owner-locked transaction.
        $row = $this->row(self::SENDERS, $key);
        $verifiedAt = $row !== false && $value->email !== null && $row['email'] === $value->email
            ? $row['verified_at'] : null;
        $this->replace(self::SENDERS, $key, $revision, $value->isEmpty() ? null : [
            ...get_object_vars($value),
            'verified_at' => $verifiedAt,
            // Any draft write invalidates an outstanding challenge; changing
            // only the name preserves an existing proof of the same address.
            'verification_token_hash' => null,
            'verification_expires_at' => null,
        ]);
    }

    /** GDPR adapter must call this inside its existing locked account lifecycle transaction. */
    public function deleteOwner(int $ownerId): void
    {
        $key = ['owner_id' => AppMailOwner::id($ownerId)];
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('Owner cleanup requires the account lifecycle transaction.');
        }
        foreach ([self::TEMPLATES, self::APPEARANCE, self::SENDERS, self::TRANSPORTS] as $table) {
            $connection->delete($table, $key);
        }
    }

    private function templateKey(int $ownerId, string $templateId, string $locale): array
    {
        MailCustomizationRecord::identity($templateId, $locale);
        return ['owner_id' => AppMailOwner::id($ownerId), 'template_id' => $templateId, 'locale' => $locale];
    }

    private function appearanceKey(int $ownerId, string $locale): array
    {
        return ['owner_id' => AppMailOwner::id($ownerId), 'locale' => MailAppearanceRecord::identity($locale)];
    }

    /** @param array<string, int|string> $key */
    private function row(string $table, array $key): array|false
    {
        $where = implode(' AND ', array_map(static fn (string $column): string => $column.' = ?', array_keys($key)));
        return $this->entityManager->getConnection()->fetchAssociative(
            'SELECT * FROM '.$table.' WHERE '.$where, array_values($key),
        );
    }

    private function replace(string $table, array $key, ?string $revision, ?array $value): void
    {
        ConditionalMailWrite::replaceInTransaction($this->entityManager->getConnection(), $table, $key, $revision, $value);
    }
}
