<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\MailAppearanceRecord;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;

final readonly class DoctrineMailAppearanceRepository implements MailAppearanceRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager) {}

    public function find(string $locale): ?MailAppearance
    {
        return $this->record($locale)?->appearance();
    }

    public function save(string $locale, MailAppearance $appearance): void
    {
        if ($appearance->isEmpty()) {
            $this->delete($locale);

            return;
        }

        $record = $this->record($locale) ?? new MailAppearanceRecord($locale);
        $record->replace($appearance);
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    public function delete(string $locale): void
    {
        $record = $this->record($locale);
        if ($record !== null) {
            $this->entityManager->remove($record);
            $this->entityManager->flush();
        }
    }

    private function record(string $locale): ?MailAppearanceRecord
    {
        return $this->entityManager->find(MailAppearanceRecord::class, MailAppearanceRecord::identity($locale));
    }
}
