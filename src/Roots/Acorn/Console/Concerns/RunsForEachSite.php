<?php

namespace Roots\Acorn\Console\Concerns;

use WP_CLI;

trait RunsForEachSite
{
    /**
     * Run a `wp acorn` command for each site on the network.
     *
     * Each site gets its own process, since the theme, plugins, and
     * configuration of a site are only loaded when WordPress boots.
     */
    protected function runForEachSite(string $command): int
    {
        if (! $this->canLaunchCommands()) {
            $this->components->error('The --network option requires WP-CLI.');

            return static::FAILURE;
        }

        $status = static::SUCCESS;

        foreach ($this->networkSiteUrls() as $url) {
            $result = $this->launchForSite("acorn {$command}", $url);

            if ($result->return_code === 0) {
                $this->components->twoColumnDetail($url, '<fg=green;options=bold>DONE</>');

                continue;
            }

            if ($this->siteLoadsWithoutAcorn($url)) {
                $this->components->twoColumnDetail($url, '<fg=yellow;options=bold>SKIPPED (Acorn not loaded)</>');

                continue;
            }

            $status = static::FAILURE;

            $this->components->twoColumnDetail($url, '<fg=red;options=bold>FAIL</>');
            $this->output->writeln(trim($result->stdout), $this->output::OUTPUT_RAW);
        }

        return $status;
    }

    /**
     * Get the URLs of the network's sites, without archived, spam, and deleted sites.
     *
     * @return string[]
     */
    protected function networkSiteUrls(): array
    {
        $sites = get_sites([
            'network_id' => get_current_network_id(),
            'number' => 0,
            'archived' => 0,
            'spam' => 0,
            'deleted' => 0,
        ]);

        return array_map(
            fn ($site) => "{$this->siteScheme((int) $site->blog_id)}://{$site->domain}{$site->path}",
            $sites,
        );
    }

    /**
     * Get the URL scheme that a site is set to use.
     *
     * Reads the option directly, since `get_home_url()` depends on the scheme
     * of the current request, and switching sites loads all of their options.
     */
    protected function siteScheme(int $siteId): string
    {
        global $wpdb;

        $home = $wpdb->get_var(
            "SELECT option_value FROM {$wpdb->get_blog_prefix($siteId)}options WHERE option_name = 'home'",
        );

        return parse_url((string) $home, PHP_URL_SCHEME) === 'https' ? 'https' : 'http';
    }

    /**
     * Determine if a site loads, but Acorn isn't loaded on it.
     *
     * The site has to report this itself after WordPress loads. Without a clear
     * answer, it counts as failing, so a broken site is never skipped.
     *
     * The answer is put together by the site, since `--debug` also outputs the
     * code that's being run.
     */
    protected function siteLoadsWithoutAcorn(string $url): bool
    {
        $code = <<<'PHP'
            $missing = did_action("wp_loaded") && ! isset(WP_CLI::get_root_command()->get_subcommands()["acorn"]);
            echo "acorn:", $missing ? "missing" : "loaded";
            PHP;

        $result = $this->launchForSite('eval ' . escapeshellarg($code), $url);

        return $result->return_code === 0 && str_contains($result->stdout, 'acorn:missing');
    }

    /**
     * Determine if commands can be launched in a separate process.
     */
    protected function canLaunchCommands(): bool
    {
        return defined('WP_CLI') && WP_CLI;
    }

    /**
     * Run a WP-CLI command for a site in a separate process.
     *
     * Errors are sent to the standard output, since WP-CLI reads one stream
     * after the other and hangs when the second one fills up.
     *
     * @return object{stdout: string, stderr: string, return_code: int}
     */
    protected function launchForSite(string $command, string $url): object
    {
        return WP_CLI::runcommand("{$command} --url=" . escapeshellarg($url) . ' 2>&1', [
            'launch' => true,
            'return' => 'all',
            'exit_error' => false,
        ]);
    }
}
