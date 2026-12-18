<?php

namespace ErnestDefoe\TrustLevels\Integration;

class NoVerdicts implements HeldVerdicts
{
    public function ham(array $userIds): array
    {
        return [];
    }
}
