<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\Post\CommentPost;

/** An AI review of an account's recent posts when it reaches the level that lifts the watch. */
interface PromotionReviewer
{
    /** Whether a review can run now (the AI check is on and has a key). */
    public function available(): bool;

    /**
     * @param CommentPost[] $posts newest first
     * @return array{verdict: string, confidence: int, reason: string}
     */
    public function review(array $posts): array;

    /** The account a "spam" verdict is flagged by, or null to log it without a flag. */
    public function flaggerId(): ?int;
}
