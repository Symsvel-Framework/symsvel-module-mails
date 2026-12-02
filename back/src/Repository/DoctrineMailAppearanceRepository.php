<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Mails\Entity\MailAppearanceRecord;
use SymSvel\Module\Mails\Mail\MailAppearance;
use SymSvel\Module\Mails\Mail\MailAppearanceRepositoryInterface;

final readonly class DoctrineMailAppearanceRepository implements MailAppearanceRepositoryInterface
{
    private const TABLE = 'symsvel_mails_appearance';

    public function __construct(private EntityManagerInterface $entityManager) {}

    public function find(string $locale): ?MailAppearance
    {
        return $this->snapshot($locale)['value'];
    }

    public function snapshot(string $locale): array
    {
        MailAppearanceRecord::identity($locale);
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT header_html, header_text, footer_html, footer_text, logo_url, logo_alt, accent_color, background_color, revision FROM '.self::TABLE.' WHERE locale = ?',
            [$locale],
        );

        return $row === false
            ? ['value' => null, 'revision' => null]
            : ['value' => new MailAppearance($row['header_html'], $row['header_text'], $row['footer_html'], $row['footer_text'],
                $row['logo_url'], $row['logo_alt'], $row['accent_color'], $row['background_color']), 'revision' => $row['revision']];
    }

    public function replaceIfCurrent(string $locale, ?string $revision, MailAppearance $appearance): void
    {
        MailAppearanceRecord::identity($locale);
        $values = $appearance->isEmpty() ? null : [
            'header_html' => $appearance->headerHtml, 'header_text' => $appearance->headerText,
            'footer_html' => $appearance->footerHtml, 'footer_text' => $appearance->footerText,
            'logo_url' => $appearance->logoUrl, 'logo_alt' => $appearance->logoAlt,
            'accent_color' => $appearance->accentColor, 'background_color' => $appearance->backgroundColor,
        ];
        ConditionalMailWrite::replace($this->entityManager->getConnection(), self::TABLE, ['locale' => $locale], $revision, $values);
    }

    public function save(string $locale, MailAppearance $appearance): void
    {
        $this->replaceIfCurrent($locale, $this->snapshot($locale)['revision'], $appearance);
    }

    public function delete(string $locale): void
    {
        $this->save($locale, new MailAppearance());
    }
}
