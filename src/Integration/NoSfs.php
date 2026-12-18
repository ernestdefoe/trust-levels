<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;

/** Without FoF Anti Spam there is no StopForumSpam client to ask. */
class NoSfs implements SfsLookup
{
    public function check(User $user): ?array
    {
        return null;
    }
}
