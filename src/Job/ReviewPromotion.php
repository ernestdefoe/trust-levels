<?php

namespace ErnestDefoe\TrustLevels\Job;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Access\Exempt;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Integration\Extensions;
use ErnestDefoe\TrustLevels\Integration\PromotionReviewer;
use ErnestDefoe\TrustLevels\LevelWriter;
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

        if (! $user || ! $config->watch('review') || Exempt::silenced($user) || $config->watched($exempt->level($user))
            || $exempt->is($user) || ! $reviewer->available()
            || $db->table('trust_events')->where('user_id', $user->id)->where('type', 'review')->exists()) {
            return;
        }

        $posts = CommentPost::query()->where('user_id', $user->id)->whereNull('hidden_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::POSTS)->get()->all();

        if (! $posts) {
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
        $newest = $posts[0];

        $writer->log((int) $user->id, 'review', null, null, null, (int) $newest->id, [
            'reason' => in_array($result['verdict'], ['spam', 'ham', 'unsure'], true) ? $result['verdict'] : 'unsure',
            'confidence' => $result['confidence'],
            'why' => mb_substr($result['reason'], 0, 300),
            'action' => $hold ? 'hold' : ($spam ? 'flag' : 'none'),
        ]);

        if (! $spam) {
            return;
        }

        $flagger = $reviewer->flaggerId();

        if ($flagger && $extensions->on('flarum-flags')) {
            $db->table('flags')->insert([
                'post_id' => $newest->id,
                'type' => 'user',
                'user_id' => $flagger,
                'reason' => 'spam',
                'reason_detail' => mb_substr("Trust Levels review on reaching links: likely spam ({$result['confidence']}%). {$result['reason']}", 0, 255),
                'created_at' => Carbon::now(),
            ]);
        }

        if ($hold) {
            $writer->set($user, min($this->from, (int) $user->getAttribute('trust_level')), 'review');
            $user->setAttribute('trust_silenced_at', Carbon::now())->save();
            $writer->log((int) $user->id, 'silenced', null, null, null, (int) $newest->id, ['reason' => 'review']);
        }
    }
}
