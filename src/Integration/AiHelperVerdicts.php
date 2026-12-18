<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Illuminate\Database\ConnectionInterface;

/**
 * AI Helper's spam check (ai_helper_spam_checks: post_id, user_id, verdict).
 * One "ham" on any of a member's posts keeps them from ever being auto-cleared.
 * composer.json conflicts with AI Helper releases before the table existed.
 */
class AiHelperVerdicts implements HeldVerdicts
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    public function ham(array $userIds): array
    {
        if (! $userIds) {
            return [];
        }

        return $this->db->table('ai_helper_spam_checks')
            ->whereIn('user_id', $userIds)
            ->where('verdict', 'ham')
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
