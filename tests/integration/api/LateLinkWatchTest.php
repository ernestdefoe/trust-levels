<?php

namespace ErnestDefoe\TrustLevels\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\LevelWriter;
use ErnestDefoe\TrustLevels\Tests\fixtures\FakeReviewer;
use ErnestDefoe\TrustLevels\Tests\fixtures\FakeReviewerProvider;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Late-link watch (1.2.0): edits that add a link go back to approval, links in
 * profiles are refused, and reaching links gets one review.
 */
class LateLinkWatchTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        FakeReviewer::$result = ['verdict' => 'spam', 'confidence' => 95, 'reason' => 'Generic filler.'];
        FakeReviewer::$calls = 0;

        $this->setting('ernestdefoe-trust-levels.installed_at', Carbon::now()->subDays(10)->toIso8601String());
        $this->setting('allow_post_editing', '-1');
        $then = Carbon::now()->subDays(5);
        $placed = Carbon::now()->subDays(4);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'nina', 'email' => 'nina@machine.local', 'is_email_confirmed' => 1, 'joined_at' => $then, 'trust_level' => 0, 'trust_level_at' => $placed],
                ['id' => 4, 'username' => 'basil', 'email' => 'basil@machine.local', 'is_email_confirmed' => 1, 'joined_at' => $then, 'trust_level' => 1, 'trust_level_at' => $placed],
                ['id' => 5, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1, 'joined_at' => $then, 'trust_level' => 0, 'trust_level_at' => $placed],
                ['id' => 6, 'username' => 'mia', 'email' => 'mia@machine.local', 'is_email_confirmed' => 1, 'joined_at' => $then, 'trust_level' => 2, 'trust_level_at' => $placed],
            ],
            'group_user' => [
                ['user_id' => 5, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'discussion.flagPosts', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'discussion.replyWithoutApproval', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'discussion.approvePosts', 'group_id' => Group::MODERATOR_ID],
                ['permission' => 'discussion.editPosts', 'group_id' => Group::MODERATOR_ID],
                ['permission' => 'fof-user-bio.editOwn', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'fof-user-bio.view', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'user.editOwnNickname', 'group_id' => Group::MEMBER_ID],
                ['permission' => 'fof.masquerade.have-profile', 'group_id' => Group::MEMBER_ID],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Ferry times', 'user_id' => 2, 'created_at' => $then, 'last_posted_at' => $then, 'comment_count' => 4, 'first_post_id' => 1, 'last_post_id' => 4, 'last_post_number' => 4, 'is_approved' => 1],
                ['id' => 2, 'title' => 'Hello from Nina', 'user_id' => 3, 'created_at' => $then, 'last_posted_at' => $then, 'comment_count' => 1, 'first_post_id' => 5, 'last_post_id' => 5, 'last_post_number' => 1, 'is_approved' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'created_at' => $then, 'content' => '<t><p>One</p></t>', 'is_approved' => 1],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'user_id' => 3, 'type' => 'comment', 'created_at' => $then, 'content' => '<r><p>See <URL url="https://docs.example.org/a">docs</URL></p></r>', 'is_approved' => 1],
                ['id' => 3, 'discussion_id' => 1, 'number' => 3, 'user_id' => 6, 'type' => 'comment', 'created_at' => $then, 'content' => '<t><p>Three</p></t>', 'is_approved' => 1],
                ['id' => 4, 'discussion_id' => 1, 'number' => 4, 'user_id' => 4, 'type' => 'comment', 'created_at' => $then->copy()->addMinute(), 'content' => '<t><p>Great forum, thanks for sharing.</p></t>', 'is_approved' => 1],
                ['id' => 5, 'discussion_id' => 2, 'number' => 1, 'user_id' => 3, 'type' => 'comment', 'created_at' => $then, 'content' => '<t><p>Hi all</p></t>', 'is_approved' => 1],
            ],
        ]);
    }

    private function enable(string ...$more): void
    {
        $this->extension('flarum-flags', 'flarum-approval', ...[...$more, 'ernestdefoe-trust-levels']);
    }

    private function api(string $method, string $path, ?int $as, array $body = []): array
    {
        $options = $as ? ['authenticatedAs' => $as] : [];

        if ($method !== 'GET') {
            $options['json'] = $body;
        }

        $response = $this->send($this->request($method, $path, $options));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function edit(int $as, int $post, string $content): array
    {
        return $this->api('PATCH', "/api/posts/$post", $as, ['data' => ['type' => 'posts', 'id' => (string) $post, 'attributes' => ['content' => $content]]]);
    }

    private function profile(int $as, array $attributes): int
    {
        return $this->api('PATCH', "/api/users/$as", $as, ['data' => ['type' => 'users', 'id' => (string) $as, 'attributes' => $attributes]])[0];
    }

    private function post(int $id): object
    {
        return $this->database()->table('posts')->where('id', $id)->first();
    }

    private function events(int $user, string $type): array
    {
        return $this->database()->table('trust_events')->where('user_id', $user)->where('type', $type)->get()->all();
    }

    // ---- edits ----------------------------------------------------------------

    #[Test]
    public function an_edit_that_adds_a_link_goes_back_to_approval(): void
    {
        $this->enable();

        [$status, $body] = $this->edit(4, 4, 'Great forum, thanks. Cheap watches at https://watches.example.com/buy');

        $this->assertSame(200, $status);
        $this->assertFalse($body['data']['attributes']['isApproved']);
        $this->assertSame(0, (int) $this->post(4)->is_approved);
        $this->assertSame(1, (int) $this->post(4)->is_private);
        $this->assertTrue($this->database()->table('flags')->where('post_id', 4)->where('type', 'approval')->exists());
        $this->assertSame(3, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'));
        $this->assertCount(1, $this->events(4, 'edit_held'));

        // Hidden from everyone else, still there for the author and moderators.
        $this->assertSame(404, $this->api('GET', '/api/posts/4', 6)[0]);
        $this->assertSame(404, $this->api('GET', '/api/posts/4', null)[0]);
        $this->assertSame(200, $this->api('GET', '/api/posts/4', 4)[0]);
        $this->assertSame(200, $this->api('GET', '/api/posts/4', 5)[0]);

        // Approving it puts it back.
        $this->assertSame(200, $this->api('PATCH', '/api/posts/4', 5, ['data' => ['type' => 'posts', 'id' => '4', 'attributes' => ['isApproved' => true]]])[0]);
        $this->assertSame(1, (int) $this->post(4)->is_approved);
        $this->assertSame(200, $this->api('GET', '/api/posts/4', 6)[0]);
        $this->assertSame(4, (int) $this->database()->table('discussions')->where('id', 1)->value('comment_count'));
    }

    #[Test]
    public function an_edit_to_a_first_post_holds_its_discussion_too(): void
    {
        $this->enable();

        $this->assertSame(200, $this->edit(3, 5, 'Hi all, contact me: seller@spam.example')[0]);

        $this->assertSame(0, (int) $this->database()->table('discussions')->where('id', 2)->value('is_approved'));
        $this->assertSame(404, $this->api('GET', '/api/discussions/2', 6)[0]);

        $this->api('PATCH', '/api/posts/5', 5, ['data' => ['type' => 'posts', 'id' => '5', 'attributes' => ['isApproved' => true]]]);
        $this->assertSame(1, (int) $this->database()->table('discussions')->where('id', 2)->value('is_approved'));
    }

    #[Test]
    public function a_held_first_post_leaves_its_tag_count_and_comes_back_once(): void
    {
        $this->enable('flarum-tags');
        $this->prepareDatabase([
            'tags' => [['id' => 1, 'name' => 'Ferries', 'slug' => 'ferries', 'discussion_count' => 1, 'position' => 0]],
            'discussion_tag' => [['discussion_id' => 2, 'tag_id' => 1]],
        ]);
        $count = fn () => (int) $this->database()->table('tags')->where('id', 1)->value('discussion_count');

        $this->edit(3, 5, 'Hi all, see https://ferry-deals.example.com');
        $this->assertSame(0, $count());

        $this->api('PATCH', '/api/posts/5', 5, ['data' => ['type' => 'posts', 'id' => '5', 'attributes' => ['isApproved' => true]]]);
        $this->assertSame(1, $count());
    }

    #[Test]
    public function edits_that_add_no_new_outside_link_stay_approved(): void
    {
        $this->enable();

        // The link it already had, text around it, and a link to this forum.
        $this->assertSame(200, $this->edit(3, 2, 'See [the docs](https://docs.example.org/a/) and http://localhost/d/1 for more')[0]);
        $this->assertSame(1, (int) $this->post(2)->is_approved);
        $this->assertSame([], $this->events(3, 'edit_held'));
    }

    #[Test]
    public function members_at_or_above_the_watch_level_and_moderators_are_not_held(): void
    {
        $this->enable();

        $this->assertSame(200, $this->edit(6, 3, 'Three, see https://example.net')[0]);
        $this->assertSame(1, (int) $this->post(3)->is_approved);

        // A moderator editing someone else's post is not the author.
        $this->assertSame(200, $this->edit(5, 4, 'Fixed link https://example.net')[0]);
        $this->assertSame(1, (int) $this->post(4)->is_approved);
    }

    #[Test]
    public function the_edit_check_can_be_turned_off(): void
    {
        $this->setting(Config::KEY, json_encode(['watch' => ['edits' => 0]]));
        $this->enable();

        $this->assertSame(200, $this->edit(4, 4, 'Now with https://watches.example.com')[0]);
        $this->assertSame(1, (int) $this->post(4)->is_approved);
    }

    #[Test]
    public function an_edit_by_a_trusted_member_costs_no_extra_queries(): void
    {
        $this->enable();
        $container = $this->app()->getContainer();
        $queries = 0;
        $container->make('db')->connection()->listen(function () use (&$queries) {
            $queries++;
        });

        $count = function (bool $on) use ($container, &$queries): int {
            $container->make(\Flarum\Settings\SettingsRepositoryInterface::class)->set(Config::KEY, json_encode(['watch' => ['edits' => $on ? 1 : 0]]));
            $container->make(Config::class)->refresh();
            $this->database()->table('posts')->where('id', 3)->update(['content' => '<t><p>Three</p></t>']);
            $queries = 0;
            $this->assertSame(200, $this->edit(6, 3, 'Three with https://example.net')[0]);

            return $queries;
        };

        // Each mode twice, after a warm-up edit, each past core's flood control.
        $runs = [];
        foreach ([false, true, false, true] as $i => $on) {
            Carbon::setTestNow(Carbon::now()->addMinutes(2 * ($i + 1)));
            $runs[] = $count($on);
        }
        Carbon::setTestNow();
        [, , $off, $on] = $runs;

        $this->assertGreaterThan(0, $off);
        $this->assertSame($off, $on);
    }

    // ---- profiles ---------------------------------------------------------------

    #[Test]
    public function a_bio_or_nickname_with_a_link_is_refused_for_watched_members(): void
    {
        $this->enable('fof-user-bio', 'flarum-nicknames');

        $this->assertSame(422, $this->profile(3, ['bio' => 'Best SEO at seo-agency.com']));
        $this->assertSame(422, $this->profile(4, ['bio' => 'Visit https://x.example']));
        $this->assertSame(422, $this->profile(3, ['nickname' => 'Nina www.casino.example']));
        $this->assertNull($this->database()->table('users')->where('id', 3)->value('bio'));

        // Plain text, "Node.js" and the like pass; a Member may link.
        $this->assertSame(200, $this->profile(3, ['bio' => 'I build things with Node.js, e.g. small tools.']));
        $this->assertSame(200, $this->profile(6, ['bio' => 'My site: https://mia.example.org']));
    }

    #[Test]
    public function a_profile_field_with_a_link_or_a_website_field_is_refused(): void
    {
        $this->enable('fof-masquerade');
        $this->database()->table('fof_masquerade_fields')->insert([
            ['id' => 1, 'name' => 'Website', 'type' => 'url', 'required' => 0, 'sort' => 1, 'on_bio' => 1, 'validation' => '', 'icon' => '', 'prefix' => ''],
            ['id' => 2, 'name' => 'About', 'type' => null, 'required' => 0, 'sort' => 2, 'on_bio' => 1, 'validation' => '', 'icon' => '', 'prefix' => ''],
        ]);

        $configure = fn (int $as, array $answers) => $this->send($this->request('POST', "/api/masquerade-answers/configure/$as", ['authenticatedAs' => $as, 'json' => $answers]))->getStatusCode();

        $this->assertSame(422, $configure(3, ['1' => 'https://spam.example.com']));
        $this->assertSame(422, $configure(3, ['2' => 'Find me at cheap-pills.shop']));
        $this->assertSame(0, $this->database()->table('fof_masquerade_answers')->where('user_id', 3)->count());

        $this->assertSame(200, $configure(3, ['2' => 'I like boats']));
        $this->assertSame(200, $configure(6, ['1' => 'https://mia.example.org']));
    }

    // ---- promotion review -------------------------------------------------------

    private function promote(int $user, int $to, string $reason = 'promoted'): void
    {
        $container = $this->app()->getContainer();
        $container->make(LevelWriter::class)->set(User::query()->find($user), $to, $reason);
    }

    #[Test]
    public function a_spam_rating_on_reaching_links_holds_the_account_and_flags_it(): void
    {
        $this->extend((new Extend\ServiceProvider())->register(FakeReviewerProvider::class));
        $this->enable();

        $this->promote(4, 2);

        $user = $this->database()->table('users')->where('id', 4)->first();
        $this->assertSame(1, FakeReviewer::$calls);
        $this->assertSame([4], FakeReviewer::$seen);
        $this->assertSame(1, (int) $user->trust_level);
        $this->assertNotNull($user->trust_silenced_at);
        $flag = $this->database()->table('flags')->where('post_id', 4)->where('type', 'user')->first();
        $this->assertSame(2, (int) $flag->user_id);
        $this->assertSame('spam', $flag->reason);
        $review = $this->events(4, 'review');
        $this->assertCount(1, $review);
        $this->assertSame('hold', json_decode($review[0]->data, true)['action']);
        $this->assertSame('review', json_decode($this->events(4, 'silenced')[0]->data, true)['reason']);

        // Once per account: a later promotion isn't reviewed again.
        $this->database()->table('users')->where('id', 4)->update(['trust_silenced_at' => null]);
        $this->promote(4, 2);
        $this->assertSame(1, FakeReviewer::$calls);
    }

    #[Test]
    public function flag_only_mode_keeps_the_promotion(): void
    {
        $this->setting(Config::KEY, json_encode(['watch' => ['review_hold' => 0]]));
        $this->extend((new Extend\ServiceProvider())->register(FakeReviewerProvider::class));
        $this->enable();

        $this->promote(4, 2);

        $user = $this->database()->table('users')->where('id', 4)->first();
        $this->assertSame(2, (int) $user->trust_level);
        $this->assertNull($user->trust_silenced_at);
        $this->assertTrue($this->database()->table('flags')->where('post_id', 4)->where('type', 'user')->exists());
    }

    #[Test]
    public function a_real_person_or_an_unsure_rating_changes_nothing_but_is_logged(): void
    {
        FakeReviewer::$result = ['verdict' => 'spam', 'confidence' => 60, 'reason' => 'Maybe.'];
        $this->extend((new Extend\ServiceProvider())->register(FakeReviewerProvider::class));
        $this->enable();

        $this->promote(4, 2);

        $this->assertSame(2, (int) $this->database()->table('users')->where('id', 4)->value('trust_level'));
        $this->assertFalse($this->database()->table('flags')->where('post_id', 4)->exists());
        $this->assertSame('none', json_decode($this->events(4, 'review')[0]->data, true)['action']);
    }

    #[Test]
    public function staff_moves_and_moves_within_the_watch_are_not_reviewed(): void
    {
        $this->extend((new Extend\ServiceProvider())->register(FakeReviewerProvider::class));
        $this->enable();

        $this->promote(3, 1);
        $this->promote(4, 2, 'staff');

        $this->assertSame(0, FakeReviewer::$calls);
        $this->assertSame(2, (int) $this->database()->table('users')->where('id', 4)->value('trust_level'));
    }

    #[Test]
    public function without_ai_helper_nobody_is_reviewed(): void
    {
        $this->enable();

        $this->promote(4, 2);

        $this->assertSame(2, (int) $this->database()->table('users')->where('id', 4)->value('trust_level'));
        $this->assertSame([], $this->events(4, 'review'));
    }
}
