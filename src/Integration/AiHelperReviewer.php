<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Illuminate\Contracts\Container\Container;

/**
 * AI Helper's spam check does the review (SpamScreener::reviewMember, AI Helper
 * 0.18+): its model, key, usage log and privacy rules. Bound only while AI
 * Helper is enabled; an older AI Helper without the method means no review.
 * Its class is made when first asked for, not at boot.
 */
class AiHelperReviewer implements PromotionReviewer
{
    private const SCREENER = 'ErnestDefoe\AiHelper\Spam\SpamScreener';

    private ?object $screener = null;

    public function __construct(private Container $container)
    {
    }

    public function available(): bool
    {
        $screener = $this->screener();

        return $screener !== null && method_exists($screener, 'reviewMember') && method_exists($screener, 'canReview')
            && $screener->canReview();
    }

    public function review(array $posts): array
    {
        $result = $this->screener()?->reviewMember($posts) ?? [];

        return [
            'verdict' => (string) ($result['verdict'] ?? 'unsure'),
            'confidence' => (int) ($result['confidence'] ?? 0),
            'reason' => (string) ($result['reason'] ?? ''),
        ];
    }

    public function flaggerId(): ?int
    {
        $screener = $this->screener();

        return $screener && method_exists($screener, 'botUserId') ? $screener->botUserId() : null;
    }

    private function screener(): ?object
    {
        if ($this->screener === null && class_exists(self::SCREENER)) {
            $this->screener = $this->container->make(self::SCREENER);
        }

        return $this->screener;
    }
}
