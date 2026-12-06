<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Entity;

use Doctrine\ORM\Mapping as ORM;
use SymSvel\Module\Mails\Mail\MailAppearance;

#[ORM\Entity]
#[ORM\Table(name: 'symsvel_mails_app_appearance')]
class AppMailAppearanceRecord
{
    #[ORM\Id]
    #[ORM\Column(name: 'owner_id', type: 'integer')]
    private int $ownerId;

    #[ORM\Id]
    #[ORM\Column(length: 5)]
    private string $locale;

    #[ORM\Column(name: 'header_html', type: 'text', nullable: true)]
    private ?string $headerHtml = null;
    #[ORM\Column(name: 'header_text', type: 'text', nullable: true)]
    private ?string $headerText = null;
    #[ORM\Column(name: 'footer_html', type: 'text', nullable: true)]
    private ?string $footerHtml = null;
    #[ORM\Column(name: 'footer_text', type: 'text', nullable: true)]
    private ?string $footerText = null;
    #[ORM\Column(name: 'logo_url', type: 'text', nullable: true)]
    private ?string $logoUrl = null;
    #[ORM\Column(name: 'logo_alt', length: 190, nullable: true)]
    private ?string $logoAlt = null;
    #[ORM\Column(name: 'accent_color', length: 7, nullable: true)]
    private ?string $accentColor = null;
    #[ORM\Column(name: 'background_color', length: 7, nullable: true)]
    private ?string $backgroundColor = null;

    #[ORM\Column(length: 32, options: ['default' => '00000000000000000000000000000000'])]
    private string $revision = '00000000000000000000000000000000';

    public function __construct(int $ownerId, string $locale)
    {
        $this->ownerId = AppMailOwner::id($ownerId);
        $this->locale = MailAppearanceRecord::identity($locale);
    }

    public function appearance(): MailAppearance
    {
        return new MailAppearance($this->headerHtml, $this->headerText, $this->footerHtml, $this->footerText,
            $this->logoUrl, $this->logoAlt, $this->accentColor, $this->backgroundColor);
    }

    public function replace(MailAppearance $appearance): void
    {
        $this->revision = bin2hex(random_bytes(16));
        $this->headerHtml = $appearance->headerHtml;
        $this->headerText = $appearance->headerText;
        $this->footerHtml = $appearance->footerHtml;
        $this->footerText = $appearance->footerText;
        $this->logoUrl = $appearance->logoUrl;
        $this->logoAlt = $appearance->logoAlt;
        $this->accentColor = $appearance->accentColor;
        $this->backgroundColor = $appearance->backgroundColor;
    }
}
