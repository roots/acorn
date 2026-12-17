<?php

namespace Roots\Acorn\Console\Commands;

use Exception;
use Illuminate\Foundation\Console\DownCommand as FoundationDownCommand;
use Illuminate\Foundation\Events\MaintenanceModeEnabled;
use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Support\Str;

class DownCommand extends FoundationDownCommand
{
    /**
     * The comment that marks a `maintenance.php` drop-in as created by Acorn.
     */
    public const DROP_IN_MARKER = 'acorn-maintenance-mode';

    /**
     * Put the application into maintenance mode.
     *
     * WordPress checks `.maintenance` before plugins and themes are loaded,
     * then serves the `maintenance.php` drop-in. The view is rendered here,
     * because Blade isn't available by then.
     *
     * @return int
     */
    public function handle()
    {
        try {
            $dropIn = $this->dropInPath();

            if (is_file($dropIn) && ! str_contains((string) file_get_contents($dropIn), self::DROP_IN_MARKER)) {
                $this->components->error("Failed to enter maintenance mode: [{$dropIn}] wasn't created by Acorn.");

                return self::FAILURE;
            }

            $wasAlreadyDown = $this->laravel->isDownForMaintenance();

            $payload = $this->getDownFilePayload();

            $this->laravel->maintenanceMode()->activate($payload);

            // The drop-in goes first so the site is never down without its page.
            $this->write($dropIn, $this->stub('maintenance.php', [
                'marker' => self::DROP_IN_MARKER,
                'payload' => var_export([
                    'redirect' => $payload['redirect'],
                    'retry' => $payload['retry'],
                    'refresh' => $payload['refresh'],
                    'status' => $payload['status'],
                    'template' => $payload['template'],
                ], true),
            ]));

            $this->write($this->flagPath(), $this->stub('dot-maintenance', [
                'secret' => $payload['secret'] === null ? 'null' : var_export(hash('sha256', $payload['secret']), true),
            ]));

            $this->laravel->get('events')->dispatch(new MaintenanceModeEnabled());

            $this->components->info(
                $wasAlreadyDown ? 'Maintenance mode options updated.' : 'Application is now in maintenance mode.',
            );

            if ($payload['secret'] !== null) {
                $this->components->info('You may bypass maintenance mode via [' . home_url($payload['secret']) . '].');
            }
        } catch (Exception $e) {
            report($e);

            $this->components->error(sprintf('Failed to enter maintenance mode: %s.', $e->getMessage()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Get the payload to be placed in the "down" file.
     *
     * @return array
     */
    protected function getDownFilePayload()
    {
        return [
            'except' => $this->excludedPaths(),
            'redirect' => $this->redirectPath(),
            'retry' => $this->getRetryTime(),
            'refresh' => $this->option('refresh'),
            'secret' => $this->getSecret(),
            'status' => (int) ($this->option('status') ?? 503),
            'template' => $this->prerenderView(),
        ];
    }

    /**
     * Render the view shown during maintenance mode.
     *
     * Uses the `--render` view, then the theme's `maintenance` or `errors.503` view, then Acorn's own.
     *
     * @return string
     */
    protected function prerenderView()
    {
        (new RegisterErrorViewPaths())();

        $views = $this->laravel['view'];
        $views->addNamespace('acorn', dirname(__DIR__, 2) . '/View/resources');

        $view = $this->option('render') ?: collect(['maintenance', 'errors.503'])->first(fn ($name) => $views->exists(
            $name,
        ), 'acorn::maintenance');

        return $views->make($view, ['retryAfter' => $this->option('retry')])->render();
    }

    /**
     * Get the path of the `.maintenance` file that WordPress checks.
     */
    protected function flagPath(): string
    {
        return rtrim(constant('ABSPATH'), '/') . '/.maintenance';
    }

    /**
     * Get the path of the `maintenance.php` drop-in that WordPress serves.
     */
    protected function dropInPath(): string
    {
        return rtrim(constant('WP_CONTENT_DIR'), '/') . '/maintenance.php';
    }

    /**
     * Fill in a stub.
     */
    protected function stub(string $name, array $replace): string
    {
        $contents = file_get_contents(__DIR__ . "/stubs/maintenance/{$name}.stub");

        // Strings are replaced one by one so a value can't be mistaken for a placeholder.
        return preg_replace_callback('/\{\{ (\w+) \}\}/', fn ($match) => $replace[$match[1]] ?? $match[0], $contents);
    }

    /**
     * Write a file without leaving a partial one behind.
     */
    protected function write(string $path, string $contents): void
    {
        $temporary = $path . '.' . Str::random(8) . '.tmp';

        if (file_put_contents($temporary, $contents) === false || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new Exception("Unable to write [{$path}]");
        }
    }
}
