<?php

namespace ErnestDefoe\TrustLevels\Watch;

use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Event\LevelChanged;
use ErnestDefoe\TrustLevels\Integration\PromotionReviewer;
use ErnestDefoe\TrustLevels\Job\ReviewPromotion;
use Illuminate\Contracts\Queue\Queue;

/**
 * A member earned the level that lifts the watch (Member by default): queue
 * one AI review of their recent posts. Earned only: a member staff moved,
 * or placed from activity before the install, isn't reviewed.
 */
class PromotionReview
{
    public function __construct(
        private Config $config,
        private PromotionReviewer $reviewer,
        private Queue $queue,
    ) {
    }

    public function handle(LevelChanged $event): void
    {
        $below = $this->config->watch('below');

        if ($event->reason !== 'promoted' || $event->from >= $below || $event->to < $below
            || ! $this->config->watch('review') || ! $this->reviewer->available()) {
            return;
        }

        $this->queue->push(new ReviewPromotion((int) $event->user->id, $event->from));
    }
}
