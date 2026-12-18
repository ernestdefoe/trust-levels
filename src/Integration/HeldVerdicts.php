<?php

namespace ErnestDefoe\TrustLevels\Integration;

/** What an AI check said about members' held posts (AI Helper). */
interface HeldVerdicts
{
    /**
     * Which of these members have a held post rated "ham" (a real person).
     *
     * @param int[] $userIds
     * @return int[]
     */
    public function ham(array $userIds): array;
}
