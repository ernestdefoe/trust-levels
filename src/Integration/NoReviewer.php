<?php

namespace ErnestDefoe\TrustLevels\Integration;

class NoReviewer implements PromotionReviewer
{
    public function available(): bool
    {
        return false;
    }

    public function review(array $posts): array
    {
        return ['verdict' => 'unsure', 'confidence' => 0, 'reason' => ''];
    }

    public function flaggerId(): ?int
    {
        return null;
    }
}
