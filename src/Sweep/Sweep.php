<?php

namespace ErnestDefoe\TrustLevels\Sweep;

use Carbon\Carbon;
use ErnestDefoe\TrustLevels\Access\Exempt;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Integration\Extensions;
use ErnestDefoe\TrustLevels\Integration\HeldVerdicts;
use ErnestDefoe\TrustLevels\Integration\SfsLookup;
use ErnestDefoe\TrustLevels\Integration\SpammerAction;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * The daily clear-out of spam accounts nobody needs to look at.
 *
 * Only ever New (level 0) accounts that are not exempt and have never had a
 * post approved (or, without flarum/approval, never posted visibly), and never
 * one whose held post AI Helper rated "ham". Two reasons, each off until the
 * admin turns it on:
 *
 *  - sfs:  joined 1-30 days ago and StopForumSpam now lists their email or
 *          sign-up address at the sweep's own (high) confidence. Catches the
 *          accounts other forums reported after they signed up here.
 *  - held: their posts have waited in the approval queue for N days with no
 *          one approving any of them.
 *
 * Clearing is FoF Anti Spam's "Mark as spammer" with the forum's own spammer
 * actions. Each account is written to trust_sweeps before anything is done to
 * it, and a dry run lists without writing or touching anything.
 */
class Sweep
{
    public const KEEP_DAYS = 180;

    private const SFS_FROM_DAYS = 1;
    private const SFS_TO_DAYS = 30;

    public function __construct(
        private ConnectionInterface $db,
        private Config $config,
        private Exempt $exempt,
        private Extensions $extensions,
        private SfsLookup $sfs,
        private SpammerAction $action,
        private HeldVerdicts $verdicts,
        private LoggerInterface $log,
        private SettingsRepositoryInterface $settings,
    ) {
    }

    /** Accounts looked at in this run (held candidates + StopForumSpam rechecks). */
    private int $looked = 0;

    /** Whether either part is on. */
    public function enabled(): bool
    {
        return $this->config->sweep('held_days') > 0 || $this->config->sweep('sfs') > 0;
    }

    /**
     * @return list<array{userId: int, username: string, reason: string, data: array<string, mixed>, status: string}>
     */
    public function run(bool $dryRun = false): array
    {
        $now = Carbon::now();
        $this->looked = 0;
        $limit = $this->config->sweep('per_run');
        $found = [];

        if (! $dryRun) {
            $this->db->table('trust_sweeps')->where('created_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->delete();
        }

        foreach ($this->held($now, $limit) as $hit) {
            $found[$hit['user']->id] = $hit;
        }

        foreach ($this->listed($now, $limit - count($found), array_keys($found)) as $hit) {
            $found[$hit['user']->id] = $hit;
        }

        $results = [];
        foreach ($found as $hit) {
            $results[] = $this->act($hit['user'], $hit['reason'], $hit['data'], $dryRun || ! $this->action->available());
        }

        if (! $dryRun) {
            $this->stamp($now, count($found), $results);
        }

        return $results;
    }

    /**
     * The last real run, even an empty one, so "did it run?" is answered on the
     * dashboard: when, accounts looked at, and what happened to those found.
     *
     * @param list<array{status: string}> $results
     */
    private function stamp(Carbon $at, int $found, array $results): void
    {
        $by = array_count_values(array_column($results, 'status'));

        $this->settings->set(Config::LAST_SWEEP, json_encode([
            'at' => $at->toIso8601String(),
            'looked' => $this->looked,
            'found' => $found,
            'cleared' => $by['cleared'] ?? 0,
            'marked' => $by['marked'] ?? 0,
            'failed' => $by['failed'] ?? 0,
            'skipped' => $by['skipped'] ?? 0,
        ]));
    }

    /**
     * Accounts whose held posts have waited held_days or more.
     *
     * @return list<array{user: User, reason: string, data: array<string, mixed>}>
     */
    private function held(Carbon $now, int $limit): array
    {
        $days = $this->config->sweep('held_days');

        if ($days <= 0 || $limit <= 0 || ! $this->extensions->on('flarum-approval')) {
            return [];
        }

        $oldest = 'min('.$this->db->getQueryGrammar()->wrap('posts.created_at').')';

        $rows = $this->heldPosts()
            ->groupBy('posts.user_id')
            ->havingRaw($oldest.' <= ?', [$now->copy()->subDays($days)])
            ->orderByRaw($oldest)
            ->limit($limit)
            ->select('posts.user_id')
            ->selectRaw('count(*) as n, '.$oldest.' as oldest')
            ->get();

        $out = [];
        $members = $this->newMembers($rows->pluck('user_id')->all());
        $this->looked += count($members);
        foreach ($members as $user) {
            $row = $rows->firstWhere('user_id', $user->id);
            $out[] = ['user' => $user, 'reason' => 'held', 'data' => [
                'posts' => (int) $row->n,
                'days' => (int) Carbon::parse($row->oldest)->diffInDays($now),
            ]];
        }

        return $out;
    }

    /**
     * Accounts from the last 30 days StopForumSpam now lists.
     *
     * @param int[] $skip
     * @return list<array{user: User, reason: string, data: array<string, mixed>}>
     */
    private function listed(Carbon $now, int $limit, array $skip): array
    {
        if ($this->config->sweep('sfs') <= 0 || $limit <= 0) {
            return [];
        }

        $ids = $this->db->table('users')
            ->whereBetween('joined_at', [$now->copy()->subDays(self::SFS_TO_DAYS), $now->copy()->subDays(self::SFS_FROM_DAYS)])
            ->where('trust_level', 0)
            ->whereNotExists($this->approvedPostBy('users.id'))
            ->when($skip, fn (Builder $q) => $q->whereNotIn('id', $skip))
            ->orderByDesc('joined_at')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $threshold = $this->config->sweep('sfs_confidence');
        $out = [];

        $members = $this->newMembers($ids);
        $this->looked += count($members);
        foreach ($members as $user) {
            $result = $this->sfs->check($user);

            if ($result !== null && $result['confidence'] >= $threshold) {
                $out[] = ['user' => $user, 'reason' => 'sfs', 'data' => $result + ['threshold' => $threshold]];
            }
        }

        return $out;
    }

    /**
     * The members among these the sweep may touch: New, not exempt, no "ham".
     *
     * @param array<int|string> $ids
     * @return list<User>
     */
    private function newMembers(array $ids): array
    {
        $ids = array_map('intval', $ids);

        if (! $ids) {
            return [];
        }

        $ham = $this->verdicts->ham($ids);

        return User::query()->whereIn('id', array_diff($ids, $ham))->with('groups')->get()
            ->filter(fn (User $u) => ! $this->exempt->is($u) && $this->exempt->level($u) === 0)
            ->values()
            ->all();
    }

    /**
     * Held comment posts by members who have never had one approved, the
     * "waiting" both the sweep and the dashboard look at.
     */
    public function heldPosts(): Builder
    {
        return $this->db->table('posts')
            ->where('posts.type', 'comment')
            ->where('posts.is_approved', false)
            ->whereNull('posts.hidden_at')
            ->whereNotNull('posts.user_id')
            ->whereNotExists($this->approvedPostBy('posts.user_id'));
    }

    /**
     * "This member has a post approved" (or, without flarum/approval, a visible
     * post), as a correlated NOT EXISTS on posts.user_id's index.
     */
    private function approvedPostBy(string $userColumn): \Closure
    {
        $approval = $this->extensions->on('flarum-approval');

        return fn (Builder $q) => $q->selectRaw('1')->from('posts as approved')
            ->whereColumn('approved.user_id', $userColumn)
            ->where('approved.type', 'comment')
            ->when($approval, fn (Builder $q) => $q->where('approved.is_approved', true), fn (Builder $q) => $q->whereNull('approved.hidden_at'));
    }

    /** Still New, nothing approved and not rated a real person, right now: a moderator or the AI check may have acted since the list was made. */
    private function stillEligible(User $user): bool
    {
        $fresh = User::query()->find($user->id);

        return $fresh
            && $this->exempt->level($fresh) === 0
            && ! $this->verdicts->ham([(int) $user->id])
            && ! $this->db->table('users')->where('users.id', $user->id)->whereExists($this->approvedPostBy('users.id'))->exists();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{userId: int, username: string, reason: string, data: array<string, mixed>, status: string}
     */
    private function act(User $user, string $reason, array $data, bool $listOnly): array
    {
        $result = ['userId' => (int) $user->id, 'username' => (string) $user->username, 'reason' => $reason, 'data' => $data, 'status' => 'listed'];

        if ($listOnly) {
            return $result;
        }

        if (! $this->stillEligible($user)) {
            $result['status'] = 'skipped';

            return $result;
        }

        // Who clears, named in the record (the audit trail): FoF's moderation account or an admin.
        $by = $this->action->actor();
        $data['by'] = $by ? ['id' => (int) $by->id, 'username' => (string) $by->username] : null;
        $result['data'] = $data;

        // Written first, so the record exists even if clearing fails half-way.
        $id = $this->db->table('trust_sweeps')->insertGetId([
            'user_id' => $user->id,
            'username' => mb_substr((string) $user->username, 0, 100),
            'reason' => $reason,
            'status' => 'clearing',
            'data' => json_encode($data),
            'created_at' => Carbon::now(),
        ]);

        try {
            // "cleared" only when the account is really gone; "marked" when FoF Anti Spam ran
            // but kept it (its Spammer actions don't delete accounts, or weren't allowed to).
            $result['status'] = $this->action->clear($user) ? 'cleared' : 'marked';
        } catch (\Throwable $e) {
            $this->log->warning("[trust-levels] sweep could not clear user {$user->id}: {$e->getMessage()}");
            $result['status'] = 'failed';
        }

        $this->db->table('trust_sweeps')->where('id', $id)->update(['status' => $result['status']]);

        return $result;
    }
}
