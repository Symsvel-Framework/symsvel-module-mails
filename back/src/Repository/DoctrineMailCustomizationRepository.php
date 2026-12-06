<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\MailCustomizationRecord;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;

final readonly class DoctrineMailCustomizationRepository implements MailCustomizationRepositoryInterface
{
    private const TABLE = 'symsvel_mails_customizations';

    public function __construct(private EntityManagerInterface $entityManager) {}

    public function find(string $templateId, string $locale): ?MailCustomization
    {
        return $this->snapshot($templateId, $locale)['value'];
    }

    public function snapshot(string $templateId, string $locale): array
    {
        MailCustomizationRecord::identity($templateId, $locale);
        // Read revision and values in one statement, bypassing stale ORM identity maps.
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT subject, html, text, revision FROM '.self::TABLE.' WHERE template_id = ? AND locale = ?',
            [$templateId, $locale],
        );

        return $row === false
            ? ['value' => null, 'revision' => null]
            : ['value' => new MailCustomization($row['subject'], $row['html'], $row['text']), 'revision' => $row['revision']];
    }

    public function replaceIfCurrent(string $templateId, string $locale, ?string $revision, MailCustomization $customization): void
    {
        MailCustomizationRecord::identity($templateId, $locale);
        ConditionalMailWrite::replace($this->entityManager->getConnection(), self::TABLE,
            ['template_id' => $templateId, 'locale' => $locale], $revision,
            $customization->isEmpty() ? null : get_object_vars($customization));
    }

    public function save(string $templateId, string $locale, MailCustomization $customization): void
    {
        $this->replaceIfCurrent($templateId, $locale, $this->snapshot($templateId, $locale)['revision'], $customization);
    }

    public function delete(string $templateId, string $locale): void
    {
        $this->save($templateId, $locale, new MailCustomization());
    }
}
