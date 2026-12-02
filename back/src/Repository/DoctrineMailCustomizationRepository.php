<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\MailCustomizationRecord;
use SymSvel\Module\Mails\Mail\MailCustomization;
use SymSvel\Module\Mails\Mail\MailCustomizationRepositoryInterface;

final readonly class DoctrineMailCustomizationRepository implements MailCustomizationRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function find(string $templateId, string $locale): ?MailCustomization
    {
        return $this->record($templateId, $locale)?->customization();
    }

    public function save(string $templateId, string $locale, MailCustomization $customization): void
    {
        if ($customization->isEmpty()) {
            $this->delete($templateId, $locale);

            return;
        }

        $record = $this->record($templateId, $locale) ?? new MailCustomizationRecord($templateId, $locale);
        $record->replace($customization);
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    public function delete(string $templateId, string $locale): void
    {
        $record = $this->record($templateId, $locale);
        if ($record !== null) {
            $this->entityManager->remove($record);
            $this->entityManager->flush();
        }
    }

    private function record(string $templateId, string $locale): ?MailCustomizationRecord
    {
        return $this->entityManager->find(MailCustomizationRecord::class, MailCustomizationRecord::identity($templateId, $locale));
    }
}
