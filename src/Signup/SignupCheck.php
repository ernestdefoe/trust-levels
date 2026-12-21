<?php

namespace ErnestDefoe\TrustLevels\Signup;

use ErnestDefoe\TrustLevels\Config;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\Event\Saving as UserSaving;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

/**
 * A new account's email address must be able to take mail, and not come from
 * a mail server or domain the admin blocked. Bots sign up with catch-all
 * domains of their own (one server behind dozens of gambling domains): they
 * pass StopForumSpam and click the confirmation link, so the mail server is
 * what gives them away. Only for sign-ups, not for staff adding a member.
 *
 * The lookup has its own short timeout and is cached per domain for a day; a
 * DNS failure lets the sign-up through (fail open), cached for 10 minutes.
 */
class SignupCheck
{
    private const DAY = 86400;
    private const RETRY = 600;

    public function __construct(
        private Config $config,
        private Resolver $resolver,
        private Cache $cache,
        private TranslatorInterface $translator,
        private LoggerInterface $log,
    ) {
    }

    public function userSaving(UserSaving $event): void
    {
        $user = $event->user;

        if ($user->exists || $event->actor->isAdmin() || ! is_string($user->email) || ! str_contains($user->email, '@')) {
            return;
        }

        $domain = self::domain($user->email);
        $reason = $domain === '' ? null : $this->refusal($domain);

        if ($reason !== null) {
            $this->log->info("[trust-levels] sign-up refused for @{$domain}: {$reason}");

            throw new ValidationException(['email' => $this->translator->trans('ernestdefoe-trust-levels.api.signup.'.($reason === 'no mail server' ? 'unreachable' : 'blocked'), ['{domain}' => $domain])]);
        }
    }

    /**
     * Why this domain is refused, or null. The reason (with the matched word or
     * server) goes to the log for the admin; the member only sees that the
     * domain isn't accepted.
     */
    public function refusal(string $domain): ?string
    {
        // The admin's "always allow" list beats every other rule.
        if (self::matches($domain, $this->config->signupList('allowed'))) {
            return null;
        }

        $words = $this->config->signupList('words');
        $blocked = $this->config->signupList('blocked');

        foreach ($words as $word) {
            if (str_contains($domain, $word)) {
                return "gambling word \"{$word}\"";
            }
        }

        if (self::matches($domain, $blocked)) {
            return 'blocked domain';
        }

        if (! $this->config->signup('mx') && ! $blocked) {
            return null;
        }

        $mail = $this->lookup($domain);

        if ($mail['status'] === 'none') {
            return $this->config->signup('mx') ? 'no mail server' : null;
        }

        foreach ($mail['hosts'] as $host) {
            if (self::matches($host, $blocked)) {
                return "blocked mail server {$host}";
            }
        }

        return null;
    }

    /** @return array{status: string, hosts: string[]} */
    private function lookup(string $domain): array
    {
        $key = 'trust-levels.mail.'.sha1($domain);
        $cached = $this->cache->get($key);

        if (is_array($cached) && isset($cached['status'], $cached['hosts'])) {
            return $cached;
        }

        $mail = $this->resolver->mail($domain);
        $this->cache->put($key, $mail, $mail['status'] === 'unknown' ? self::RETRY : self::DAY);

        return $mail;
    }

    /** The host is an entry or under one ("mail.testitesti.top" matches "testitesti.top"). */
    private static function matches(string $host, array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($host === $entry || str_ends_with($host, '.'.$entry)) {
                return true;
            }
        }

        return false;
    }

    public static function domain(string $email): string
    {
        $domain = strtolower(trim(substr($email, strrpos($email, '@') + 1), " .\t\n\r"));

        if ($domain !== '' && preg_match('/[^\x20-\x7e]/', $domain) && function_exists('idn_to_ascii')) {
            $domain = (string) idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        return preg_match('/^[a-z0-9.-]+\.[a-z0-9-]{2,}$/', $domain) ? $domain : '';
    }
}
