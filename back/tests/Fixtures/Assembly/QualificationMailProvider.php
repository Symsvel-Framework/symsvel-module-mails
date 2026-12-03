<?php

declare(strict_types=1);

namespace App;

use SymSvel\Module\Mails\Mail\AppMailTemplateAccessProvider;
use SymSvel\Module\Mails\Mail\MailTemplate;
use SymSvel\Module\Mails\Mail\MailTemplateProviderInterface;

/** Synthetic business module contract for the disposable assembly only. */
final class QualificationMailProvider implements MailTemplateProviderInterface, AppMailTemplateAccessProvider
{
    public function templates(): iterable
    {
        $paths = ['subject' => 'qualification/subject.twig', 'html' => 'qualification/body.html.twig', 'text' => 'qualification/body.txt.twig'];
        yield new MailTemplate('qualification.notice', ['en' => $paths, 'fr' => $paths], [], [], 'restricted');
    }

    public function allows(int $ownerId, string $templateId): ?bool
    {
        return $templateId === 'qualification.notice' ? $ownerId === 7 : null;
    }
}
