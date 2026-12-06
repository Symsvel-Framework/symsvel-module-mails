<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Resolve both address families. Failure of either query must fail closed. */
interface AppSmtpDnsResolver
{
    /** @return list<string> All returned A and AAAA addresses, including alias targets. */
    public function addresses(string $host): array;
}
