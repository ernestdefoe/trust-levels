<?php

namespace ErnestDefoe\TrustLevels\Tests\fixtures;

use ErnestDefoe\TrustLevels\Integration\PromotionReviewer;
use Flarum\Foundation\AbstractServiceProvider;

class FakeReviewerProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(PromotionReviewer::class, FakeReviewer::class);
    }
}
