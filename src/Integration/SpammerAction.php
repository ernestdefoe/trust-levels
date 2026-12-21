<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;

/** What clearing an account does: FoF Anti Spam's "Mark as spammer". */
interface SpammerAction
{
    public function available(): bool;

    /** Runs it; true when the account is gone afterwards (false: kept, as the forum's spammer actions are set). */
    public function clear(User $user): bool;
}
