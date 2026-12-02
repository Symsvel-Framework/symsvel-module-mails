<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Authenticated App identity; never accept an owner ID from request content. */
interface AppMailBearerIdentity extends AppMailAccountLock
{
    public function resolve(string $rawBearer): ?int;
}
