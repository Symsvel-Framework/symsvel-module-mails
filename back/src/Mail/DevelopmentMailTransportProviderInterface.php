<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Optional declaration for named test transports; existing real providers remain compatible. */
interface DevelopmentMailTransportProviderInterface extends MailTransportProviderInterface
{
    /** @return iterable<string> IDs owned by this provider, available only in kernel.environment=dev. */
    public function developmentOnlyTransports(): iterable;
}
