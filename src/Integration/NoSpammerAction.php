<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;

/** Without FoF Anti Spam the sweep only lists; it never clears. */
class NoSpammerAction implements SpammerAction
{
    public function available(): bool
    {
        return false;
    }

    public function clear(User $user): bool
    {
        return false;
    }

    public function actor(): ?User
    {
        return null;
    }
}
