<?php

namespace ErnestDefoe\TrustLevels\Signup;

/** Looks up where a domain takes mail. */
interface Resolver
{
    /**
     * `ok` with its mail servers, `none` when the domain can't receive mail
     * (it doesn't exist, has no mail server or address, or says so with a
     * null MX), or `unknown` when the lookup failed (sign-ups then go through).
     *
     * @return array{status: 'ok'|'none'|'unknown', hosts: string[]}
     */
    public function mail(string $domain): array;
}
