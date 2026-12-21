<?php

namespace ErnestDefoe\TrustLevels\Console;

use ErnestDefoe\TrustLevels\Sweep\Sweep;
use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

/**
 * php flarum trust-levels:sweep [--dry-run].
 *
 * Daily (scheduled): clears the spam accounts the Spam tab's settings describe.
 * With --dry-run it only lists who it would clear, and changes nothing.
 */
class SweepCommand extends AbstractCommand
{
    public function __construct(private Sweep $sweep)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('trust-levels:sweep')
            ->setDescription('Clear New accounts that StopForumSpam now lists, or whose posts waited too long for approval.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list who would be cleared.');
    }

    protected function fire(): int
    {
        if (! $this->sweep->enabled()) {
            $this->info('The sweep is off (Trust Levels → Spam).');

            return 0;
        }

        $dry = (bool) $this->input->getOption('dry-run');

        foreach ($this->sweep->run($dry) as $r) {
            $why = $r['reason'] === 'held'
                ? "held: {$r['data']['posts']} post(s), oldest {$r['data']['days']} days"
                : 'sfs: '.implode(', ', array_map(fn ($k, $v) => "$k {$v}%", array_keys($r['data']['fields']), $r['data']['fields']));
            $by = isset($r['data']['by']['username']) ? ' by '.$r['data']['by']['username'] : '';
            $this->info(sprintf('%-8s #%d %s (%s)%s', $r['status'], $r['userId'], $r['username'], $why, $by));
        }

        $this->info($dry ? 'Dry run: nothing was changed.' : 'Done.');

        return 0;
    }
}
