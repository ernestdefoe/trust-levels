<?php

namespace ErnestDefoe\TrustLevels\Tests\fixtures;

use ErnestDefoe\TrustLevels\Signup\Resolver;
use Flarum\Foundation\AbstractServiceProvider;

class FakeResolverProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(Resolver::class, FakeResolver::class);
    }
}
