<?php

namespace ErnestDefoe\TrustLevels\Tests\fixtures;

use ErnestDefoe\TrustLevels\Signup\Resolver;

/** Answers from a table the test sets; counts lookups. Unlisted domains are `ok` with their own name. */
class FakeResolver implements Resolver
{
    public static array $answers = [];
    public static array $calls = [];

    public function mail(string $domain): array
    {
        self::$calls[] = $domain;

        return self::$answers[$domain] ?? ['status' => 'ok', 'hosts' => ['mx.'.$domain]];
    }
}
