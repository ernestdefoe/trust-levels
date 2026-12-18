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

/** Without FoF Anti Spam the sweep can only list. */
class SweepWithoutAntiSpamTest extends ConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'ernestdefoe-trust-levels');
        $this->prepareDatabase([
            User::class => [['id' => 2, 'username' => 'seedspam', 'email' => 'seedspam@example.com', 'is_email_confirmed' => 1, 'joined_at' => Carbon::now()->subDays(25), 'trust_level' => 0, 'trust_level_at' => Carbon::now()->subDays(25)]],
            Discussion::class => [['id' => 1, 'title' => 'Help', 'user_id' => 1, 'created_at' => Carbon::now()->subDays(90), 'comment_count' => 1, 'first_post_id' => 1, 'last_post_number' => 2, 'is_approved' => 1]],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Hi</p></t>', 'created_at' => Carbon::now()->subDays(90), 'is_approved' => 1],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Essay</p></t>', 'created_at' => Carbon::now()->subDays(22), 'is_approved' => 0],
            ],
        ]);
        $this->setting('ernestdefoe-trust-levels.config', json_encode(['sweep' => ['held_days' => 21]]));
    }

    #[Test]
    public function it_lists_but_clears_nothing(): void
    {
        $output = $this->runCommand(['command' => 'trust-levels:sweep']);

        $this->assertStringContainsString('listed   #2 seedspam', $output);
        $this->assertNotNull($this->database()->table('users')->find(2));
        $this->assertSame(0, $this->database()->table('trust_sweeps')->count());
    }
}
