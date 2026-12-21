<?php

namespace ErnestDefoe\TrustLevels;

use ErnestDefoe\TrustLevels\Http\RememberActor;
use ErnestDefoe\TrustLevels\Tracking\Tracker;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\User\User;

class Provider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(Config::class);
        $this->container->singleton(RememberActor::class);
        $this->container->bind(Integration\NewMemberQueue::class, Integration\NoQueue::class);
        $this->container->bind(Integration\SfsLookup::class, Integration\NoSfs::class);
        $this->container->bind(Integration\SpammerAction::class, Integration\NoSpammerAction::class);
        $this->container->bind(Integration\HeldVerdicts::class, Integration\NoVerdicts::class);
        $this->container->bind(Integration\PromotionReviewer::class, Integration\NoReviewer::class);
        $this->container->bind(Signup\Resolver::class, Signup\UdpResolver::class);
    }

    public function boot(Tracker $tracker): void
    {
        // A visit: core's last-seen write, the first one each day.
        User::saving(fn (User $user) => $tracker->saving($user));
    }
}
