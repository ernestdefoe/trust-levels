<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;

/** Looks an existing account up in StopForumSpam again (FoF Anti Spam's client). */
interface SfsLookup
{
    /**
     * The highest confidence (0-100) StopForumSpam now gives the account's
     * email or sign-up address, with what matched; null when no lookup is
     * possible or it failed (the sweep then leaves the account alone).
     *
     * @return array{confidence: float, fields: array<string, float>}|null
     */
    public function check(User $user): ?array;
}
