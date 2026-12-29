<?php

namespace Roots\Acorn\Console\Commands;

use Illuminate\Foundation\Console\OptimizeCommand as FoundationOptimizeCommand;
use Roots\Acorn\Console\Concerns\GracefullyCallsCommands;
use Symfony\Component\Console\Input\InputOption;

class OptimizeCommand extends FoundationOptimizeCommand
{
    use GracefullyCallsCommands;

    /**
     * Configure the command.
     */
    protected function configure(): void
    {
        parent::configure();

        $this->addOption(
            'network',
            null,
            InputOption::VALUE_NONE,
            'Cache the configuration of every site on a multisite network',
        );
    }

    /**
     * Execute the console command.
     *
     * With `--network`, the configuration is cached for each site first. The
     * other files are shared between sites, so they're only cached once.
     *
     * @return int
     */
    public function handle()
    {
        $status = static::SUCCESS;

        if ($this->cachesNetworkConfiguration()) {
            $status = $this->call('config:cache', ['--network' => true]);
        }

        parent::handle();

        return $status;
    }

    /**
     * Get the commands that should be run to optimize the framework.
     *
     * @return array
     */
    protected function getOptimizeTasks()
    {
        $tasks = parent::getOptimizeTasks();

        return $this->cachesNetworkConfiguration() ? array_diff($tasks, ['config:cache']) : $tasks;
    }

    /**
     * Determine if the configuration should be cached for every site.
     */
    protected function cachesNetworkConfiguration(): bool
    {
        $except = array_map('trim', explode(',', $this->option('except') ?? ''));

        return (
            $this->hasOption('network')
            && $this->option('network')
            && $this->laravel->cachesConfigurationPerSite()
            && in_array('config:cache', parent::getOptimizeTasks(), true)
            && ! array_intersect(['config', 'config:cache'], $except)
        );
    }

    /**
     * Call another console command without output.
     *
     * Silently skip the command if it does not exist.
     *
     * @param  \Symfony\Component\Console\Command\Command|string  $command
     * @return int
     */
    public function callSilent($command, array $arguments = [])
    {
        return $this->gracefulCallSilent($command, $arguments);
    }
}
