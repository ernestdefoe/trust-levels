<?php

namespace ErnestDefoe\TrustLevels\Job;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Access\Exempt;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Integration\Extensions;
use ErnestDefoe\TrustLevels\Integration\PromotionReviewer;
use ErnestDefoe\TrustLevels\LevelWriter;
use Flarum\Flags\Flag;
use Flarum\Post\CommentPost;
use Flarum\Queue\AbstractJob;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The promotion review, off the request: one AI call over the member's last
 * posts, once per account, logged whatever it says. A confident "spam" flags
 * their newest post for a moderator (as AI Helper's account) and, with "keep
 * on hold" on, puts them back to the level they came from, on hold, until a
 * moderator lifts it. Nothing is ever deleted.
 *
 * Everything is checked again when it runs: the member may have been moved,
 * put on hold or reviewed while it queued.
 */
class ReviewPromotion extends AbstractJob
{
    public const POSTS = 10;

    public function __construct(protected int $userId, protected int $from)
    {
    }

    public function handle(
        Config $config,
        PromotionReviewer $reviewer,
        LevelWriter $writer,
        Exempt $exempt,
        Extensions $extensions,
        ConnectionInterface $db,
        LoggerInterface $log,
    ): void {
        $user = User::query()->find($this->userId);
        $posts = $user && $this->eligible($user, $config, $reviewer, $exempt, $db)
            ? CommentPost::query()->where('user_id', $user->id)->whereNull('hidden_at')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::POSTS)->get()->all()
            : [];

        if (! $user || ! $posts) {
            return;
        }

        try {
            $result = $reviewer->review($posts);
        } catch (\Throwable $e) {
            // No verdict: the promotion stands, as it would without the review.
            $log->warning('[trust-levels] promotion review of user '.$user->id.' failed: '.$e->getMessage());

            return;
        }

        $spam = $result['verdict'] === 'spam' && $result['confidence'] >= $config->watch('review_confidence');
        $hold = $spam && $config->watch('review_hold');
        $flagger = $spam && $extensions->on('flarum-flags') ? $reviewer->flaggerId() : null;

        // The verdict, its flag and the hold land together or not at all.
        $db->transaction(fn () => $this->act($user, $posts[0], $result, $spam, $hold, $flagger, $writer));
    }

    /** Still at the level that lifts the watch, not on hold, not staff, not reviewed yet. */
    private function eligible(User $user, Config $config, PromotionReviewer $reviewer, Exempt $exempt, ConnectionInterface $db): bool
    {
        return $config->watch('review') && ! Exempt::silenced($user) && ! $config->watched($exempt->level($user))
            && ! $exempt->is($user) && $reviewer->available()
            && ! $db->table('trust_events')->where('user_id', $user->id)->where('type', 'review')->exists();
    }

    /** @param array{verdict: string, confidence: int, reason: string} $result */
    private function act(User $user, CommentPost $newest, array $result, bool $spam, bool $hold, ?int $flagger, LevelWriter $writer): void
    {
        $writer->log((int) $user->id, 'review', null, null, null, (int) $newest->id, [
            'reason' => in_array($result['verdict'], ['spam', 'ham', 'unsure'], true) ? $result['verdict'] : 'unsure',
            'confidence' => $result['confidence'],
            'why' => mb_substr($result['reason'], 0, 300),
            'action' => $hold ? 'hold' : ($spam ? 'flag' : 'none'),
        ]);

        if ($flagger) {
            $flag = new Flag();
            $flag->post_id = $newest->id;
            $flag->type = 'user';
            $flag->user_id = $flagger;
            $flag->reason = 'spam';
            $flag->reason_detail = mb_substr("Trust Levels review on reaching links: likely spam ({$result['confidence']}%). {$result['reason']}", 0, 255);
            $flag->created_at = Carbon::now();
            $flag->save();
        }

        if ($hold) {
            $writer->set($user, min($this->from, (int) $user->getAttribute('trust_level')), 'review');
            $user->setAttribute('trust_silenced_at', Carbon::now())->save();
            $writer->log((int) $user->id, 'silenced', null, null, null, (int) $newest->id, ['reason' => 'review']);
        }
    }
}
