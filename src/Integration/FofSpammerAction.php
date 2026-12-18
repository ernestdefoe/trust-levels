<?php

namespace ErnestDefoe\TrustLevels\Integration;

use FoF\AntiSpam\Command\MarkUserAsSpammer;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * FoF Anti Spam's "Mark as spammer", with the forum's own spammer actions (as a
 * moderator's click would), acted on by FoF's moderation account when one is
 * set. It never reports to StopForumSpam: an automatic clear is not a
 * person's judgement.
 */
class FofSpammerAction implements SpammerAction
{
    public function __construct(
        private Dispatcher $bus,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    public function available(): bool
    {
        return true;
    }

    public function clear(User $user): void
    {
        $actorId = (int) $this->settings->get(FlagAccount::SETTING);
        $actor = $actorId ? User::query()->find($actorId) : null;

        $this->bus->dispatch(new MarkUserAsSpammer($user, ['reportToSfs' => false], $actor));
    }
}
