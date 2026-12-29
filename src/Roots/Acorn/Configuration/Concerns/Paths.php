<?php

namespace Roots\Acorn\Configuration\Concerns;

use Illuminate\Support\Env;
use Illuminate\Support\Str;
use Roots\Acorn\Application;
use Roots\Acorn\Bootstrap\RegisterFacades;
use Roots\Acorn\Filesystem\Filesystem;
use RuntimeException;

trait Paths
{
    /**
     * Infer the application's base directory from the environment.
     *
     * @return string
     */
    public static function inferBasePath()
    {
        return match (true) {
            isset($_ENV['APP_BASE_PATH']) => $_ENV['APP_BASE_PATH'],
            defined('ACORN_BASEPATH') => constant('ACORN_BASEPATH'),
            is_file($composerPath = get_theme_file_path('composer.json')) => dirname($composerPath),
            is_dir($appPath = get_theme_file_path('app')) => dirname($appPath),
            optional($vendorPath = (new Filesystem())->closest(dirname(__DIR__, 6), 'composer.json'), 'is_file')
                => dirname($vendorPath),
            default => dirname(__DIR__, 5),
        };
    }

    /**
     * Register and configure the application's paths.
     *
     * @return $this
     */
    public function withPaths(
        ?string $app = null,
        ?string $config = null,
        ?string $storage = null,
        ?string $resources = null,
        ?string $public = null,
        ?string $bootstrap = null,
        ?string $lang = null,
        ?string $database = null,
    ) {
        $paths = array_filter(compact(
            'app',
            'config',
            'storage',
            'resources',
            'public',
            'bootstrap',
            'lang',
            'database',
        ));

        $defaults = $this->defaultPaths();

        if (isset($paths['storage']) && ! isset($paths['bootstrap'])) {
            $defaults['bootstrap'] = $this->storageBootstrapPath($paths['storage']);
        }

        $this->app->usePaths($paths + $defaults);

        return $this;
    }

    /**
     * Resolve the bootstrap path for a storage path passed to `withPaths()`.
     */
    protected function storageBootstrapPath(string $storage): string
    {
        $default = rtrim($storage, '\\/') . '/framework';

        $path = $this->normalizeApplicationPath('bootstrap', $default);

        if ($path === $default && ! is_dir("{$path}/cache")) {
            (new Filesystem())->makeDirectory("{$path}/cache", 0o755, true, true);
        }

        return $path;
    }

    /**
     * Use the configured default paths.
     */
    public function defaultPaths(): array
    {
        $paths = [];

        foreach (['app', 'config', 'storage', 'resources', 'public', 'lang', 'database'] as $path) {
            $paths[$path] = $this->normalizeApplicationPath($path);
        }

        $paths['bootstrap'] = $this->normalizeApplicationPath('bootstrap', "{$paths['storage']}/framework");

        return $paths;
    }

    /**
     * Normalize a relative or absolute path to an application directory.
     */
    protected function normalizeApplicationPath(string $path, ?string $default = null): string
    {
        $key = strtoupper($path);

        if (! is_null($env = Env::get("ACORN_{$key}_PATH"))) {
            return Str::startsWith($env, ['/', '\\']) ? $env : $this->app->basePath($env);
        }

        if (defined("ACORN_{$key}_PATH")) {
            return constant("ACORN_{$key}_PATH");
        }

        return $default ?? $this->findPath($path);
    }

    /**
     * Find a path that is configurable by the developer.
     */
    protected function findPath(string $path): string
    {
        $path = trim($path, '\\/');

        $method = $path === 'app' ? 'path' : "{$path}Path";

        $searchPaths = [
            method_exists($this->app, $method) ? $this->app->{$method}() : null,
            $this->app->basePath($path),
            get_theme_file_path($path),
        ];

        return collect($searchPaths)
            ->filter(fn ($path) => is_string($path) && is_dir($path))
            ->whenEmpty(fn ($paths) => $paths->add($this->fallbackPath($path)))
            ->unique()
            ->first();
    }

    /**
     * Fallbacks for path types.
     */
    protected function fallbackPath(string $path): string
    {
        return $path === 'storage' ? $this->fallbackStoragePath() : $this->app->basePath($path);
    }

    /**
     * Ensure that all of the storage directories exist.
     */
    protected function fallbackStoragePath(): string
    {
        $files = new Filesystem();
        $path = Str::finish(WP_CONTENT_DIR, '/cache/acorn');

        $directories = [
            'framework/cache/data',
            'framework/views',
            'framework/sessions',
            'logs',
        ];

        foreach ($directories as $directory) {
            if ($files->isDirectory("{$path}/{$directory}")) {
                continue;
            }

            $files->makeDirectory("{$path}/{$directory}", 0o755, true, true);
        }

        // Another storage path can still be passed to `withPaths()`, so wait until the manifests are needed.
        $this->app->beforeBootstrapping(RegisterFacades::class, fn (
            Application $app,
        ) => $this->ensureFallbackStorageIsUsable($app, $path, $directories));

        return $path;
    }

    /**
     * Ensure that the package and service manifests can be read from or written to the fallback storage path.
     *
     * Acorn can boot without the other directories, so missing ones are only logged when debugging.
     *
     * @param  string[]  $directories
     *
     * @throws RuntimeException
     */
    protected function ensureFallbackStorageIsUsable(Application $app, string $path, array $directories): void
    {
        if ($app->storagePath() !== $path) {
            return;
        }

        foreach ([$app->getCachedPackagesPath(), $app->getCachedServicesPath()] as $manifest) {
            if (! Str::startsWith($manifest, "{$path}/") || is_file($manifest)) {
                continue;
            }

            if (is_dir($directory = dirname($manifest)) && is_writable($directory)) {
                continue;
            }

            throw new RuntimeException(
                "The Acorn storage directory [{$path}] must be present and writable. "
                . 'Set ACORN_STORAGE_PATH to a writable directory that contains framework/cache: '
                . 'https://roots.io/acorn/docs/hosting/',
            );
        }

        if (! defined('WP_DEBUG') || ! WP_DEBUG) {
            return;
        }

        if ($missing = array_filter($directories, fn ($directory) => ! @is_dir("{$path}/{$directory}"))) {
            error_log(sprintf(
                'Acorn could not create [%s] in the storage directory [%s]. '
                . 'Make it writable, or set ACORN_STORAGE_PATH to a writable directory that contains framework/cache: '
                . 'https://roots.io/acorn/docs/hosting/',
                implode(', ', $missing),
                $path,
            ));
        }
    }
}
