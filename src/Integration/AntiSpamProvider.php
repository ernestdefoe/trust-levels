<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\Foundation\AbstractServiceProvider;

/** Registered only while FoF Anti Spam is enabled (Extend\Conditional in extend.php). */
class AntiSpamProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(SfsLookup::class, FofSfs::class);
        $this->container->bind(SpammerAction::class, FofSpammerAction::class);
    }
}
