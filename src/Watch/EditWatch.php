<?php

namespace ErnestDefoe\TrustLevels\Watch;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Access\Exempt;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\LevelWriter;
use Flarum\Foundation\Config as AppConfig;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Saving as PostSaving;
use Illuminate\Database\ConnectionInterface;

/**
 * Sleepers post something harmless, get it approved, then edit a link in.
 * An edit by a watched member (New or Basic by default) that adds an outside
 * link the post did not have goes back to flarum/approval's queue, the way a
 * new held post does: hidden from everyone but the author and moderators, with
 * an approval flag, and its discussion held with it when it is the first post.
 *
 * Registered only while flarum/approval is on. Costs nothing for anyone else:
 * the level is a column on the actor, checked before anything is read.
 */
class EditWatch
{
    public function __construct(
        private Config $config,
        private Exempt $exempt,
        private LevelWriter $writer,
        private AppConfig $app,
        private ConnectionInterface $db,
    ) {
    }

    public function postSaving(PostSaving $event): void
    {
        $post = $event->post;
        $actor = $event->actor;

        if (! $post instanceof CommentPost || ! $post->exists || ! $post->getAttribute('is_approved') || ! $post->isDirty('content')
            || $actor->isGuest() || (int) $post->user_id !== (int) $actor->id
            || ! $this->config->watch('edits') || ! $this->config->watched($this->exempt->level($actor))
            || $this->exempt->is($actor)) {
            return;
        }

        $added = Links::added((string) $post->getRawOriginal('content'), (string) $post->parsed_content, strtolower($this->app->url()->getHost()));

        if (! $added) {
            return;
        }

        $post->setAttribute('is_approved', false);

        $post->afterSave(function (CommentPost $post) use ($added, $actor) {
            $discussion = $post->discussion;

            if ((int) $post->number === 1) {
                $discussion->setAttribute('is_approved', false);
            }

            // The reply no longer counts in public totals until it is approved again
            // (flarum/approval refreshes them on approval).
            $discussion->refreshCommentCount()->refreshLastPost()->save();
            $actor->refreshCommentCount()->save();

            if (! $this->db->table('flags')->where('post_id', $post->id)->where('type', 'approval')->exists()) {
                $this->db->table('flags')->insert([
                    'post_id' => $post->id,
                    'type' => 'approval',
                    'created_at' => Carbon::now(),
                ]);
            }

            $this->writer->log((int) $actor->id, 'edit_held', null, null, null, (int) $post->id, ['links' => array_slice($added, 0, 5)]);
        });
    }
}
