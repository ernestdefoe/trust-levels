<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;

/** What clearing an account does: FoF Anti Spam's "Mark as spammer". */
interface SpammerAction
{
    public function available(): bool;

    public function clear(User $user): void;
}
