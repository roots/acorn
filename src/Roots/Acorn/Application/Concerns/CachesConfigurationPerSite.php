<?php

namespace Roots\Acorn\Application\Concerns;

use Illuminate\Support\Collection;

trait CachesConfigurationPerSite
{
    /**
     * Get the path to the configuration cache file.
     *
     * Configuration contains values that differ between the sites of a
     * multisite network, like the table prefix, URL, locale, and theme
     * paths, so each site has its own file.
     *
     * @return string
     */
    public function getCachedConfigPath()
    {
        $path = parent::getCachedConfigPath();

        return $this->cachesConfigurationPerSite() ? $this->siteCachedConfigPath($path, get_current_blog_id()) : $path;
    }

    /**
     * Determine if each site has its own configuration cache file.
     */
    public function cachesConfigurationPerSite(): bool
    {
        return function_exists('is_multisite') && is_multisite();
    }

    /**
     * Get the configuration cache files to remove for the current site.
     *
     * Includes the file that earlier versions shared between sites.
     *
     * @return string[]
     */
    public function getSiteCachedConfigPaths(): array
    {
        $path = $this->getCachedConfigPath();
        $shared = parent::getCachedConfigPath();

        // Leave Acorn's files alone when an application overrides the path.
        if ($path !== $this->siteCachedConfigPath($shared, get_current_blog_id())) {
            return [$path];
        }

        return [$path, $shared];
    }

    /**
     * Get the configuration cache files to remove for every site that shares
     * the current cache directory.
     *
     * @return string[]
     */
    public function getNetworkCachedConfigPaths(): array
    {
        $paths = $this->getSiteCachedConfigPaths();

        if (! isset($paths[1]) || ! is_dir($directory = dirname($paths[1]))) {
            return $paths;
        }

        $file = basename($paths[1]);

        return Collection::make(scandir($directory))
            ->filter(
                fn ($name) => (
                    preg_match('/-blog_(\d+)(?:\.php)?$/', $name, $matches)
                    && $name === $this->siteCachedConfigPath($file, (int) $matches[1])
                ),
            )
            ->map(fn ($name) => "{$directory}/{$name}")
            ->merge($paths)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Add a site's ID to the name of the configuration cache file.
     */
    protected function siteCachedConfigPath(string $path, int $siteId): string
    {
        return preg_replace('/(\.php)?$/D', "-blog_{$siteId}$1", $path, 1);
    }
}
