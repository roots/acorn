<?php

namespace Roots\Acorn\Console\Commands;

use Illuminate\Foundation\Console\ConfigClearCommand as FoundationConfigClearCommand;

class ConfigClearCommand extends FoundationConfigClearCommand
{
    /**
     * Execute the console command.
     *
     * On multisite, this removes the cached configuration of every site that
     * shares the current cache directory, since deploys and Composer scripts
     * run this command without selecting a site.
     *
     * @return void
     */
    public function handle()
    {
        if (! $this->laravel->cachesConfigurationPerSite()) {
            parent::handle();

            return;
        }

        $this->files->delete($this->laravel->getNetworkCachedConfigPaths());

        $this->components->info('Configuration cache cleared successfully.');
    }
}
