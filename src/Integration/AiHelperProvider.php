<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\Foundation\AbstractServiceProvider;

/** Registered only while AI Helper is enabled (Extend\Conditional in extend.php). */
class AiHelperProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(HeldVerdicts::class, AiHelperVerdicts::class);
        $this->container->bind(PromotionReviewer::class, AiHelperReviewer::class);
    }
}
