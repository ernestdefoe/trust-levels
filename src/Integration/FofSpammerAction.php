<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\AntiSpam\Command\MarkUserAsSpammer;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * FoF Anti Spam's "Mark as spammer", with the forum's own spammer actions (as a
 * moderator's click would). It acts as FoF's moderation account when that
 * account may delete members, otherwise as the forum's first admin: since FoF
 * Anti Spam 2.0.13 each spammer action runs only if the actor may do it, so a
 * guest or a plain bot account would quietly delete nothing. It never reports
 * to StopForumSpam: an automatic clear is not a person's judgement.
 */
class FofSpammerAction implements SpammerAction
{
    private User|null|false $actor = false;

    public function __construct(
        private Dispatcher $bus,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    public function available(): bool
    {
        return true;
    }

    public function clear(User $user): bool
    {
        $id = (int) $user->id;
        $this->bus->dispatch(new MarkUserAsSpammer($user, ['reportToSfs' => false], $this->actor()));

        return ! User::query()->whereKey($id)->exists();
    }

    /** Who clears, looked up once per run (see the class comment). */
    private function actor(): ?User
    {
        if ($this->actor === false) {
            $id = (int) $this->settings->get(FlagAccount::SETTING);
            $bot = $id ? User::query()->find($id) : null;

            $this->actor = $bot && ($bot->isAdmin() || $bot->hasPermission('user.delete'))
                ? $bot
                : User::query()->whereHas('groups', fn ($q) => $q->where('id', Group::ADMINISTRATOR_ID))->orderBy('id')->first();
        }

        return $this->actor;
    }
}
