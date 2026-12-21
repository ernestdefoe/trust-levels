<?php

namespace ErnestDefoe\TrustLevels\Tests\integration\api;

use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Signup\UdpResolver;
use ErnestDefoe\TrustLevels\Tests\fixtures\FakeResolver;
use ErnestDefoe\TrustLevels\Tests\fixtures\FakeResolverProvider;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/** Sign-up email check (1.3.0): the domain must take mail and not be on the admin's lists. */
class SignupCheckTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        FakeResolver::$calls = [];
        FakeResolver::$answers = [
            'no-mail.example' => ['status' => 'none', 'hosts' => []],
            'ring-one.example' => ['status' => 'ok', 'hosts' => ['mail.testitesti.top']],
            'dns-down.example' => ['status' => 'unknown', 'hosts' => []],
        ];

        $this->setting('allow_sign_up', '1');
        $this->extend((new Extend\ServiceProvider())->register(FakeResolverProvider::class));
        $this->extension('ernestdefoe-trust-levels');
    }

    /** @return array{0: int, 1: string} status and body, through the API as a guest (or the given user). */
    private function signUp(string $domain, ?int $as = null): array
    {
        $this->n++;
        $this->app();
        $actor = $as ? \Flarum\User\User::query()->findOrFail($as) : new \Flarum\User\Guest();
        $client = $this->app()->getContainer()->make(\Flarum\Api\Client::class);
        $response = $client->withActor($actor)
            ->withParentRequest(\Flarum\Http\RequestUtil::withActor(new \Laminas\Diactoros\ServerRequest(), $actor))
            ->withErrorHandling()
            ->withBody(['data' => ['type' => 'users', 'attributes' => [
                'username' => 'probe'.$this->n, 'email' => "probe{$this->n}@{$domain}", 'password' => 'correct-horse-battery',
            ]]])
            ->post('/users');

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /** The translated message, or its key where no English pack is installed (local test forums). */
    private function assertMessage(string $body, string $key, string $text): void
    {
        $detail = (string) (json_decode($body, true)['errors'][0]['detail'] ?? '');

        $this->assertTrue($detail === "ernestdefoe-trust-levels.api.signup.$key" || str_contains($detail, $text), $detail);
    }

    private function users(): int
    {
        return $this->database()->table('users')->count();
    }

    #[Test]
    public function a_domain_that_takes_no_mail_is_refused_with_a_clear_message(): void
    {
        $before = $this->users();
        [$status, $body] = $this->signUp('no-mail.example');

        $this->assertSame(422, $status);
        $this->assertMessage($body, 'unreachable', "couldn't find a mail server for no-mail.example");
        $this->assertStringContainsString('/data/attributes/email', stripslashes($body));
        $this->assertSame($before, $this->users());
    }

    #[Test]
    public function a_domain_behind_a_blocked_mail_server_is_refused(): void
    {
        [$status, $body] = $this->signUp('ring-one.example');

        $this->assertSame(422, $status);
        $this->assertMessage($body, 'blocked', "can't accept sign-ups from ring-one.example");
    }

    #[Test]
    public function a_gambling_word_or_a_blocked_domain_is_refused_without_a_lookup(): void
    {
        $this->assertSame(422, $this->signUp('ohmyspins.example')[0]);
        $this->assertSame(422, $this->signUp('mail.testitesti.top')[0]);
        $this->assertSame([], FakeResolver::$calls);
    }

    #[Test]
    public function real_domains_and_a_failed_lookup_go_through(): void
    {
        [$s, $b] = $this->signUp('gmail.example');
        $this->assertSame(201, $s, $b);
        $this->assertSame(201, $this->signUp('dns-down.example')[0], 'fail open');
    }

    #[Test]
    public function each_domain_is_looked_up_once(): void
    {
        $this->signUp('gmail.example');
        $this->signUp('gmail.example');
        $this->signUp('no-mail.example');
        $this->signUp('no-mail.example');

        $this->assertSame(['gmail.example', 'no-mail.example'], FakeResolver::$calls);
    }

    #[Test]
    public function an_admin_adding_a_member_is_not_checked(): void
    {
        $this->assertSame(201, $this->signUp('no-mail.example', 1)[0]);
    }

    #[Test]
    public function switched_off_with_empty_lists_nothing_is_looked_up(): void
    {
        $this->setting(Config::KEY, json_encode(['signup' => ['mx' => 0, 'blocked' => '', 'words' => '']]));

        $this->assertSame(201, $this->signUp('no-mail.example')[0]);
        $this->assertSame(201, $this->signUp('casino.example')[0]);
        $this->assertSame([], FakeResolver::$calls);
    }

    #[Test]
    public function the_admin_lists_are_editable(): void
    {
        $this->setting(Config::KEY, json_encode(['signup' => ['mx' => 1, 'blocked' => "badmx.example\n", 'words' => 'lottery']]));
        FakeResolver::$answers['ring-two.example'] = ['status' => 'ok', 'hosts' => ['in.badmx.example']];

        $this->assertSame(422, $this->signUp('ring-two.example')[0]);
        $this->assertSame(422, $this->signUp('biglottery.example')[0]);
        $this->assertSame(201, $this->signUp('ohmyspins.example')[0], 'the default words were replaced');
        $this->assertSame(201, $this->signUp('ring-one.example')[0], 'the default server was replaced');
    }

    #[Test]
    public function the_always_allow_list_beats_the_words_and_the_blocked_list(): void
    {
        $this->setting(Config::KEY, json_encode(['signup' => ['allowed' => "spinsoft.de, abetting.org\nring-one.example"]]));

        $this->assertSame(201, $this->signUp('spinsoft.de')[0], 'word "spins"');
        $this->assertSame(201, $this->signUp('mail.abetting.org')[0], 'word "betting", under an allowed domain');
        $this->assertSame(201, $this->signUp('ring-one.example')[0], 'behind the blocked mail server');
        $this->assertSame(422, $this->signUp('ohmyspins.example')[0], 'not on the list');
        $this->assertSame([], array_values(array_diff(FakeResolver::$calls, ['ohmyspins.example'])), 'allowed domains are not looked up');
    }

    #[Test]
    public function the_member_never_sees_the_matched_word(): void
    {
        [$status, $body] = $this->signUp('ohmyspins.example');

        $this->assertSame(422, $status);
        $this->assertStringNotContainsString('spins"', stripslashes($body));
        $this->assertStringNotContainsString('gambling', $body);
    }

    // ---- the DNS client's parser ------------------------------------------------

    /** A reply to $query with these answer records (type, rdata), name compression pointing at the question. */
    private static function reply(int $id, string $query, int $flags, array $records): string
    {
        $out = pack('nnnnnn', $id, $flags, 1, count($records), 0, 0).substr($query, 12);
        foreach ($records as [$type, $rdata]) {
            $out .= "\xC0\x0C".pack('nnNn', $type, 1, 300, strlen($rdata)).$rdata;
        }

        return $out;
    }

    #[Test]
    public function the_parser_reads_mx_hosts_null_mx_nxdomain_and_refuses_bad_replies(): void
    {
        $q = UdpResolver::packet(7, 'ring.example', 15);
        $mx = fn (string $host) => "\x00\x0A".implode('', array_map(fn ($l) => chr(strlen($l)).$l, explode('.', $host)))."\x00";

        $this->assertSame(['rcode' => 0, 'answers' => ['mail.testitesti.top']], UdpResolver::parse(self::reply(7, $q, 0x8180, [[15, $mx('MAIL.testitesti.top')]]), 7, 15));
        // A compressed MX target: "mx" + pointer to "ring.example" in the question.
        $this->assertSame(['mx.ring.example'], UdpResolver::parse(self::reply(7, $q, 0x8180, [[15, "\x00\x0A\x02mx\xC0\x0C"]]), 7, 15)['answers']);
        $this->assertSame([''], UdpResolver::parse(self::reply(7, $q, 0x8180, [[15, "\x00\x00\x00"]]), 7, 15)['answers'], 'null MX');
        $this->assertSame(3, UdpResolver::parse(self::reply(7, $q, 0x8183, []), 7, 15)['rcode']);
        $this->assertNull(UdpResolver::parse(self::reply(8, $q, 0x8180, []), 7, 15), 'wrong id');
        $this->assertNull(UdpResolver::parse(self::reply(7, $q, 0x8382, []), 7, 15), 'truncated / SERVFAIL');
        $this->assertNull(UdpResolver::parse(substr(self::reply(7, $q, 0x8180, [[15, $mx('a.b')]]), 0, -3), 7, 15), 'cut short');
        $loopAt = strlen($q) + 2 + 10 + 2; // header + question, answer name, fixed fields, MX preference
        $this->assertNull(UdpResolver::parse(self::reply(7, $q, 0x8180, [[15, "\x00\x0A".pack('n', 0xC000 | $loopAt)]]), 7, 15), 'pointer loop');
        $this->assertNull(UdpResolver::packet(1, 'a..b', 15));
    }
}
