<?php

namespace Roots\Acorn\Console\Commands;

use Illuminate\Cache\Console\ClearCommand as FoundationClearCommand;
use Roots\Acorn\Cache\NetworkFileStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'cache:clear')]
class CacheClearCommand extends FoundationClearCommand
{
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
            'Clear the cache for every site on a multisite network',
        );
    }

    /**
     * Get the cache instance for the command.
     *
     * With `--network`, a file store that's separate for each site is
     * cleared for every site at once.
     *
     * @return \Illuminate\Cache\Repository
     */
    protected function cache()
    {
        $name = $this->argument('store') ?? $this->cache->getDefaultDriver();
        $config = $this->laravel['config']->get("cache.stores.{$name}");

        if (
            ! $this->option('network')
            || ! function_exists('is_multisite')
            || ! is_multisite()
            || ! ($config['per_site'] ?? true)
            || ($config['driver'] ?? null) !== 'file'
            || ! preg_match('#/blog_\d+$#', $config['path'] ?? '')
        ) {
            return parent::cache();
        }

        $base = fn ($path) => $path ? preg_replace('#/blog_\d+$#', '', $path) : $path;

        $store = new NetworkFileStore($this->laravel['files'], $base($config['path']), $config['permission'] ?? null);
        $store->setLockDirectory($base($config['lock_path'] ?? null));

        $cache = $this->cache->repository($store, [...$config, 'store' => $name]);

        return empty($this->tags()) ? $cache : $cache->tags($this->tags());
    }
}
