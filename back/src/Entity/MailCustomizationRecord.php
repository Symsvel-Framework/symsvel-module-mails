<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Entity;

use Doctrine\ORM\Mapping as ORM;
use SymSvel\Module\Mails\Mail\MailCustomization;

#[ORM\Entity]
#[ORM\Table(name: 'symsvel_mails_customizations')]
class MailCustomizationRecord
{
    #[ORM\Id]
    #[ORM\Column(name: 'template_id', length: 190)]
    private string $templateId;

    #[ORM\Id]
    #[ORM\Column(length: 5)]
    private string $locale;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $subject = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $html = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $text = null;

    #[ORM\Column(length: 32, options: ['default' => '00000000000000000000000000000000'])]
    private string $revision = '00000000000000000000000000000000';

    public function __construct(string $templateId, string $locale)
    {
        self::identity($templateId, $locale);
        $this->templateId = $templateId;
        $this->locale = $locale;
    }

    /** @return array{templateId: string, locale: string} */
    public static function identity(string $templateId, string $locale): array
    {
        if (strlen($templateId) > 190 || !preg_match('/^[a-z][a-z0-9_.-]+$/D', $templateId)
            || !preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D', $locale)) {
            throw new \InvalidArgumentException('Invalid mail customization identity.');
        }

        return ['templateId' => $templateId, 'locale' => $locale];
    }

    public function customization(): MailCustomization
    {
        return new MailCustomization($this->subject, $this->html, $this->text);
    }

    public function replace(MailCustomization $customization): void
    {
        $this->revision = bin2hex(random_bytes(16));
        $this->subject = $customization->subject;
        $this->html = $customization->html;
        $this->text = $customization->text;
    }
}
