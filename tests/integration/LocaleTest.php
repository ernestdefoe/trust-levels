<?php

namespace ErnestDefoe\TrustLevels\Tests\integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The English strings, read the way Flarum reads them (ICU MessageFormat, the
 * `messages+intl-icu` domain): every count reads right at 0, 1 and 2 ("can add
 * 1 image", not "1 images"), and every key the server uses exists, so no raw
 * key reaches a page. (Extension strings don't reach the integration app's
 * translator, so this builds its own.).
 */
class LocaleTest extends TestCase
{
    private const NS = 'ernestdefoe-trust-levels.';

    private static ?Translator $translator = null;

    private function t(string $key, array $params = []): string
    {
        if (! self::$translator) {
            self::$translator = new Translator('en');
            self::$translator->addLoader('yaml', new YamlFileLoader());
            self::$translator->addResource('yaml', __DIR__.'/../../locale/en.yml', 'en', 'messages+intl-icu');
        }

        $text = self::$translator->trans(self::NS.$key, $params);
        $this->assertNotSame(self::NS.$key, $text, "missing string $key");

        return $text;
    }

    /** @return array<string, array{0: string, 1: string, 2: array<int, string>}> key, the count's name, what 0 / 1 / 2 read as */
    public static function counts(): array
    {
        return [
            'limit: links' => ['api.limits.links', 'max', ['add no links', 'add 1 link to', 'add 2 links']],
            'limit: images' => ['api.limits.images', 'max', ['add no images', 'add 1 image to', 'add 2 images']],
            'limit: mentions' => ['api.limits.mentions', 'max', ['mention no one', 'mention 1 person', 'mention 2 people']],
            'limit: wait' => ['api.limits.post_seconds', 'max', ['every 0 seconds', 'once every second', 'every 2 seconds']],
            'limit: wait left' => ['api.limits.post_seconds', 'over', ['in 0 seconds', 'in 1 second.', 'in 2 seconds']],
            'limit: discussions' => ['api.limits.discussions_day', 'max', ["can't start discussions.", 'start 1 discussion a day', 'start 2 discussions a day']],
            'limit: messages' => ['api.limits.messages_day', 'max', ["can't send private messages", 'send 1 private message a day', 'send 2 private messages a day']],
            'composer: links' => ['forum.composer.links', 'max', ['of 0 links', 'of 1 link', 'of 2 links']],
            'composer: images' => ['forum.composer.images', 'max', ['of 0 images', 'of 1 image', 'of 2 images']],
            'unlocks: links' => ['forum.unlocks.links', 'value', ['0 links', '1 link in', '2 links']],
            'unlocks: images' => ['forum.unlocks.images', 'value', ['0 images', '1 image in', '2 images']],
            'unlocks: mentions' => ['forum.unlocks.mentions', 'value', ['0 people', '1 person', '2 people']],
            'unlocks: wait' => ['forum.unlocks.post_seconds', 'value', ['0 seconds', '1 second', '2 seconds']],
            'unlocks: discussions' => ['forum.unlocks.discussions_day', 'value', ['0 discussions', '1 discussion a day', '2 discussions']],
            'unlocks: messages' => ['forum.unlocks.messages_day', 'value', ['0 private messages', '1 private message a day', '2 private messages']],
            'dashboard: last run' => ['admin.dashboard.last_run', 'count', ['(0 members', '(1 member,', '(2 members']],
            'missing: visits' => ['admin.missing.days_visited', 'count', ['0 more visit days', '1 more visit day', '2 more visit days']],
            'missing: discussions' => ['admin.missing.topics_entered', 'count', ['0 more discussions', '1 more discussion', '2 more discussions']],
            'missing: posts read' => ['admin.missing.posts_read', 'count', ['0 more posts read', '1 more post read', '2 more posts read']],
            'missing: minutes' => ['admin.missing.read_minutes', 'count', ['0 more minutes', '1 more minute reading', '2 more minutes']],
            'missing: replies' => ['admin.missing.replied_topics', 'count', ['0 more discussions replied', '1 more discussion replied', '2 more discussions replied']],
            'missing: likes given' => ['admin.missing.likes_given', 'count', ['0 more likes given', '1 more like given', '2 more likes given']],
            'missing: likes' => ['admin.missing.likes_received', 'count', ['0 more likes', '1 more like', '2 more likes']],
            'missing: likers' => ['admin.missing.likes_received_users', 'count', ['0 more people', '1 more person', '2 more people']],
            'missing: like days' => ['admin.missing.likes_received_days', 'count', ['0 more days', '1 more day', '2 more days']],
        ];
    }

    #[Test]
    #[DataProvider('counts')]
    public function every_count_reads_right_at_zero_one_and_two(string $key, string $count, array $expect): void
    {
        foreach ([0, 1, 2] as $n) {
            // The server passes Flarum-style '{name}' keys; the other numbers are 3.
            $params = ['{level}' => 'Basic', '{max}' => 3, '{over}' => 3, '{value}' => 3, '{count}' => 3, '{time}' => 'now', '{seconds}' => 3, '{'.$count.'}' => $n];
            $text = $this->t($key, $params);

            $this->assertStringContainsString($expect[$n], $text, "$key with $count = $n");
            $this->assertStringNotContainsString('{', $text, "$key with $count = $n");
        }
    }

    #[Test]
    public function every_key_the_server_uses_exists(): void
    {
        $keys = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src')) as $file) {
            if ($file->getExtension() === 'php') {
                preg_match_all("/'ernestdefoe-trust-levels\.([a-z_.]+[a-z_])'/", (string) file_get_contents($file->getPathname()), $m);
                $keys = array_merge($keys, $m[1]);
            }
        }

        // Built from a name: one per limit.
        foreach (['links', 'images', 'mentions', 'post_seconds', 'discussions_day', 'messages_day', 'lifted'] as $limit) {
            $keys[] = 'api.limits.'.$limit;
        }

        foreach (array_unique($keys) as $key) {
            if (! str_ends_with($key, '.') && ! in_array($key, ['manage', 'bypassLimits', 'config', 'installed_at', 'last_run', 'last_sweep', 'totals', 'run', 'reach'], true)) {
                $this->t($key, ['{level}' => 'Basic', '{max}' => 1, '{over}' => 1, '{user}' => 'Ana', '{url}' => 'x']);
            }
        }

        $this->assertNotEmpty($keys);
    }
}
