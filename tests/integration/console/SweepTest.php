<?php

namespace ErnestDefoe\TrustLevels\Tests\integration\console;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Integration\HeldVerdicts;
use ErnestDefoe\TrustLevels\Integration\SfsLookup;
use ErnestDefoe\TrustLevels\Integration\SpammerAction;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * The daily clear-out: only New accounts with nothing ever approved, never one
 * AI Helper rated a real person, logged before anything is done, and a dry run
 * that changes nothing.
 */
class SweepTest extends ConsoleTestCase
{
    /** user id => SFS confidence; missing = lookup failed */
    private array $sfs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'fof-anti-spam', 'ernestdefoe-trust-levels');

        $new = fn (int $id, string $name, int $joinedDaysAgo, int $level = 0) => [
            'id' => $id, 'username' => $name, 'email' => "$name@example.com", 'is_email_confirmed' => 1,
            'joined_at' => Carbon::now()->subDays($joinedDaysAgo), 'trust_level' => $level, 'trust_level_at' => Carbon::now()->subDays($joinedDaysAgo),
        ];
        $post = fn (int $id, int $user, int $daysAgo, bool $approved, int $discussion = 1, int $number = 0) => [
            'id' => $id, 'discussion_id' => $discussion, 'number' => $number ?: $id, 'user_id' => $user, 'type' => 'comment',
            'content' => '<t><p>Post '.$id.'</p></t>', 'created_at' => Carbon::now()->subDays($daysAgo), 'is_approved' => $approved,
        ];

        $this->prepareDatabase([
            User::class => [
                $new(2, 'seedspam', 25),      // held 22 days: cleared
                $new(3, 'realperson', 30),    // held 25 days, AI rated ham: kept
                $new(4, 'approvedonce', 60),  // held 25 days but approved before: kept
                $new(5, 'basicmember', 60, 1), // level 1: kept
                $new(7, 'recentheld', 6),     // held 5 days: kept
                $new(8, 'sfslisted', 10),     // no posts, SFS 95: cleared
                $new(9, 'sfsweak', 10),       // SFS 60: kept
                $new(10, 'sfsold', 40),       // SFS 99 but joined 40 days ago: kept
            ],
            'group_user' => array_map(fn ($id) => ['user_id' => $id, 'group_id' => Group::MEMBER_ID], [2, 3, 4, 5, 7, 8, 9, 10]),
            Discussion::class => [
                ['id' => 1, 'title' => 'Help', 'user_id' => 1, 'created_at' => Carbon::now()->subDays(90), 'comment_count' => 1, 'first_post_id' => 1, 'last_post_number' => 1, 'is_approved' => 1],
                ['id' => 2, 'title' => 'Mastering digital transformation', 'user_id' => 2, 'created_at' => Carbon::now()->subDays(22), 'comment_count' => 1, 'first_post_id' => 20, 'last_post_number' => 1, 'is_approved' => 0],
            ],
            Post::class => [
                $post(1, 1, 90, true, 1, 1),
                $post(20, 2, 22, false, 2, 1),
                $post(30, 3, 25, false, 1, 2),
                $post(40, 4, 50, true, 1, 3),
                $post(41, 4, 25, false, 1, 4),
                $post(50, 5, 25, false, 1, 5),
                $post(70, 7, 5, false, 1, 6),
            ],
        ]);

        $this->setting('ernestdefoe-trust-levels.config', json_encode(['sweep' => ['held_days' => 21, 'sfs' => 1, 'sfs_confidence' => 90]]));
        $this->setting('fof-anti-spam.actions.deleteUser', '1');
        $this->setting('fof-anti-spam.actions.deletePosts', '1');
        $this->setting('fof-anti-spam.actions.deleteDiscussions', '1');
        $this->sfs = [8 => 95.0, 9 => 60.0, 10 => 99.0, 2 => 0.0, 3 => 0.0, 4 => 0.0, 7 => 0.0];
    }

    /** Boot, then swap StopForumSpam and AI Helper for fakes (FoF's real Mark as spammer stays). */
    private function fakes(): void
    {
        $this->app();
        $container = $this->app->getContainer();
        $sfs = $this->sfs;

        $container->instance(SfsLookup::class, new class($sfs) implements SfsLookup {
            public function __construct(private array $map)
            {
            }

            public function check(User $user): ?array
            {
                return array_key_exists($user->id, $this->map) ? ['confidence' => $this->map[$user->id], 'fields' => ['email' => $this->map[$user->id]]] : null;
            }
        });
        $container->instance(HeldVerdicts::class, new class implements HeldVerdicts {
            public function ham(array $userIds): array
            {
                return array_values(array_intersect($userIds, [3]));
            }
        });
    }

    private function userIds(): array
    {
        return $this->database()->table('users')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function a_dry_run_lists_who_would_go_and_changes_nothing(): void
    {
        $this->fakes();
        $before = $this->userIds();

        $output = $this->runCommand(['command' => 'trust-levels:sweep', '--dry-run' => true]);

        $this->assertStringContainsString('#2 seedspam (held: 1 post(s), oldest 22 days)', $output);
        $this->assertStringContainsString('#8 sfslisted (sfs: email 95%)', $output);
        foreach (['realperson', 'approvedonce', 'basicmember', 'recentheld', 'sfsweak', 'sfsold', 'admin'] as $kept) {
            $this->assertStringNotContainsString($kept, $output);
        }
        $this->assertStringContainsString('Dry run: nothing was changed.', $output);
        $this->assertSame($before, $this->userIds());
        $this->assertSame(0, $this->database()->table('trust_sweeps')->count());
        $this->assertNull($this->database()->table('settings')->where('key', 'ernestdefoe-trust-levels.last_sweep')->value('value'), 'a dry run leaves no stamp');
    }

    #[Test]
    public function it_clears_through_fof_anti_spam_and_keeps_a_record_that_outlives_the_account(): void
    {
        $this->fakes();

        $this->runCommand(['command' => 'trust-levels:sweep']);

        $ids = $this->userIds();
        $this->assertNotContains(2, $ids);
        $this->assertNotContains(8, $ids);
        foreach ([1, 3, 4, 5, 7, 9, 10] as $kept) {
            $this->assertContains($kept, $ids);
        }

        // FoF's Mark as spammer took the held discussion and post with the account.
        $this->assertNull($this->database()->table('posts')->find(20));
        $this->assertNull($this->database()->table('discussions')->find(2));
        $this->assertNotNull($this->database()->table('posts')->find(30));

        $rows = $this->database()->table('trust_sweeps')->orderBy('user_id')->get();
        $this->assertSame([2, 8], $rows->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['held', 'sfs'], $rows->pluck('reason')->all());
        $this->assertSame(['cleared', 'cleared'], $rows->pluck('status')->all());
        $this->assertSame(22, json_decode($rows[0]->data, true)['days']);
    }

    #[Test]
    public function an_account_fof_keeps_is_recorded_as_marked_not_cleared(): void
    {
        $this->setting('fof-anti-spam.actions.deleteUser', '0');
        $this->fakes();

        $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertContains(2, $this->userIds());
        $this->assertSame(['marked', 'marked'], $this->database()->table('trust_sweeps')->orderBy('user_id')->pluck('status')->all());
    }

    #[Test]
    public function a_moderation_account_that_cannot_delete_falls_back_to_an_admin(): void
    {
        // FoF's moderation account set to a plain member (user 3 is kept by the sweep).
        $this->setting(\FoF\AntiSpam\ContentFilter\FlagAccount::SETTING, '3');
        $this->fakes();

        $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertNotContains(2, $this->userIds());
        $rows = $this->database()->table('trust_sweeps')->orderBy('user_id')->get();
        $this->assertSame(['cleared', 'cleared'], $rows->pluck('status')->all());
        // The record names who cleared: the first admin, not the member set as FoF's account.
        $this->assertSame(1, json_decode($rows[0]->data, true)['by']['id']);
    }

    #[Test]
    public function every_real_run_leaves_a_stamp_even_an_empty_one(): void
    {
        $this->fakes();
        $this->runCommand(['command' => 'trust-levels:sweep']);

        $stamp = json_decode((string) $this->database()->table('settings')->where('key', 'ernestdefoe-trust-levels.last_sweep')->value('value'), true);
        $this->assertSame(2, $stamp['found']);
        $this->assertSame(2, $stamp['cleared']);
        $this->assertSame(0, $stamp['marked']);
        $this->assertGreaterThanOrEqual(2, $stamp['looked']);
        $this->assertNotEmpty($stamp['at']);

        // Nobody left to clear: the next run still says it ran.
        $this->runCommand(['command' => 'trust-levels:sweep']);
        $again = json_decode((string) $this->database()->table('settings')->where('key', 'ernestdefoe-trust-levels.last_sweep')->value('value'), true);
        $this->assertSame(0, $again['found']);
        $this->assertSame(0, $again['cleared']);
    }

    #[Test]
    public function the_record_is_written_before_clearing_so_a_failure_is_still_logged(): void
    {
        $this->fakes();
        $this->app->getContainer()->instance(SpammerAction::class, new class implements SpammerAction {
            public function available(): bool
            {
                return true;
            }

            public function clear(User $user): bool
            {
                throw new \RuntimeException('boom');
            }

            public function actor(): ?User
            {
                return null;
            }
        });

        $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertSame(['failed', 'failed'], $this->database()->table('trust_sweeps')->orderBy('user_id')->pluck('status')->all());
        $this->assertContains(2, $this->userIds());
    }

    #[Test]
    public function a_post_approved_while_the_sweep_runs_saves_the_account(): void
    {
        $this->fakes();
        $db = $this->database();
        // The held list is made first, then StopForumSpam is asked: approve seedspam's post in between.
        $this->app->getContainer()->instance(SfsLookup::class, new class($db) implements SfsLookup {
            public function __construct(private $db)
            {
            }

            public function check(User $user): ?array
            {
                $this->db->table('posts')->where('id', 20)->update(['is_approved' => true]);

                return ['confidence' => 0.0, 'fields' => []];
            }
        });

        $output = $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertStringContainsString('skipped  #2 seedspam', $output);
        $this->assertContains(2, $this->userIds());
        $this->assertSame(0, $this->database()->table('trust_sweeps')->count());
    }

    #[Test]
    public function a_ham_verdict_written_while_the_sweep_runs_saves_the_account(): void
    {
        $this->fakes();
        // The ham list is empty when the list is made; the AI rates seedspam "ham" before it is cleared.
        $verdicts = new class implements HeldVerdicts {
            public int $calls = 0;

            public function ham(array $userIds): array
            {
                return $this->calls++ === 0 ? [] : array_values(array_intersect($userIds, [2, 3]));
            }
        };
        $this->app->getContainer()->instance(HeldVerdicts::class, $verdicts);
        $output = $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertStringContainsString('skipped  #2 seedspam', $output);
        $this->assertContains(2, $this->userIds());
        $this->assertSame(0, $this->database()->table('trust_sweeps')->where('user_id', 2)->count());
    }

    #[Test]
    public function an_sfs_lookup_that_fails_leaves_the_account_alone(): void
    {
        $this->sfs = [];
        $this->setting('ernestdefoe-trust-levels.config', json_encode(['sweep' => ['sfs' => 1, 'sfs_confidence' => 90]]));
        $this->fakes();

        $output = $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertStringNotContainsString('#8', $output);
        $this->assertContains(8, $this->userIds());
    }

    #[Test]
    public function it_is_off_until_the_admin_turns_it_on(): void
    {
        $this->setting('ernestdefoe-trust-levels.config', '{}');
        $this->fakes();

        $this->assertStringContainsString('The sweep is off', $this->runCommand(['command' => 'trust-levels:sweep']));
        $this->assertCount(9, $this->userIds());
    }

    #[Test]
    public function the_dashboard_shows_who_waits_and_who_was_cleared(): void
    {
        $this->fakes();
        $this->runCommand(['command' => 'trust-levels:sweep']);

        $response = $this->send($this->request('GET', '/api/trust-levels/dashboard', ['authenticatedAs' => 1]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true)['data'];

        // Still waiting: New, never approved. The level-1 member and the once-approved one are not listed.
        $this->assertSame(['realperson', 'recentheld'], array_column($data['waiting'], 'username'));
        $this->assertSame(['sfslisted', 'seedspam'], array_column($data['cleared'], 'username'));
        $this->assertTrue($data['sweepOn']);
        $this->assertSame(2, $data['lastSweep']['cleared']);
    }
}
