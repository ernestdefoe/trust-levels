<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\AntiSpam\Command\MarkUserAsSpammer;
use FoF\AntiSpam\ContentFilter\FlagAccount;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * FoF Anti Spam's "Mark as spammer", with the forum's own spammer actions (as a
 * moderator's click would), acted on by FoF's moderation account when one is
 * set. It never reports to StopForumSpam: an automatic clear is not a
 * person's judgement.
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

    public function clear(User $user): void
    {
        $this->bus->dispatch(new MarkUserAsSpammer($user, ['reportToSfs' => false], $this->actor()));
    }

    /** FoF's moderation account, looked up once per run. */
    private function actor(): ?User
    {
        if ($this->actor === false) {
            $id = (int) $this->settings->get(FlagAccount::SETTING);
            $this->actor = $id ? User::query()->find($id) : null;
        }

        return $this->actor;
    }
}
