<?php

namespace Roots\Acorn\Console\Commands;

use Illuminate\Container\Container;
use Illuminate\Foundation\Console\ConfigCacheCommand as FoundationConfigCacheCommand;
use Illuminate\Support\Facades\Facade;
use Roots\Acorn\Console\Concerns\GetsFreshApplication;
use Roots\Acorn\Console\Concerns\RunsForEachSite;
use Symfony\Component\Console\Input\InputOption;

class ConfigCacheCommand extends FoundationConfigCacheCommand
{
    use GetsFreshApplication {
        getFreshConfiguration as getPristineConfiguration;
    }
    use RunsForEachSite;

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
     * @return int
     */
    public function handle()
    {
        if ($this->hasOption('network') && $this->option('network') && $this->laravel->cachesConfigurationPerSite()) {
            $this->components->info('Caching the configuration of every site.');

            return $this->runForEachSite('config:cache');
        }

        parent::handle();

        return static::SUCCESS;
    }

    /**
     * Call another console command without output.
     *
     * On multisite, only the current site's configuration is cleared before
     * it's cached again, so caching one site keeps the others' configuration.
     *
     * @param  \Symfony\Component\Console\Command\Command|string  $command
     * @return int
     */
    public function callSilent($command, array $arguments = [])
    {
        if ($command === 'config:clear' && $this->laravel->cachesConfigurationPerSite()) {
            $this->files->delete($this->laravel->getSiteCachedConfigPaths());

            return static::SUCCESS;
        }

        return parent::callSilent($command, $arguments);
    }

    /**
     * Get a fresh copy of the application configuration.
     *
     * Nonexistent providers are filtered out, and the container and facades
     * are pointed back at this application afterwards.
     *
     * @return array
     */
    protected function getFreshConfiguration()
    {
        try {
            $config = $this->getPristineConfiguration();
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->laravel);
            Container::setInstance($this->laravel);
        }

        $config['app']['providers'] = array_filter($config['app']['providers'], 'class_exists');

        return $config;
    }
}
