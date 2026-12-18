<?php

namespace ErnestDefoe\TrustLevels\Tests\fixtures;

use ErnestDefoe\TrustLevels\Integration\PromotionReviewer;

/** A stand-in for AI Helper's review: says what the test sets, counts its calls. */
class FakeReviewer implements PromotionReviewer
{
    public static array $result = ['verdict' => 'spam', 'confidence' => 95, 'reason' => 'Generic filler.'];
    public static int $calls = 0;
    public static array $seen = [];

    public function available(): bool
    {
        return true;
    }

    public function review(array $posts): array
    {
        self::$calls++;
        self::$seen = array_map(fn ($p) => (int) $p->id, $posts);

        return self::$result;
    }

    public function flaggerId(): ?int
    {
        return 2;
    }
}
