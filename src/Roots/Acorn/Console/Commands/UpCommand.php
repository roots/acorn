<?php

namespace Roots\Acorn\Console\Commands;

use Exception;
use Illuminate\Foundation\Console\UpCommand as FoundationUpCommand;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;

class UpCommand extends FoundationUpCommand
{
    /**
     * Bring the application out of maintenance mode.
     *
     * @return int
     */
    public function handle()
    {
        try {
            $flag = rtrim(constant('ABSPATH'), '/') . '/.maintenance';
            $dropIn = rtrim(constant('WP_CONTENT_DIR'), '/') . '/maintenance.php';

            if (! $this->laravel->maintenanceMode()->active() && ! is_file($flag)) {
                $this->components->info('Application is already up.');

                return self::SUCCESS;
            }

            $this->laravel->maintenanceMode()->deactivate();

            // The flag goes first so the site is never down without its page.
            if (is_file($flag)) {
                unlink($flag);
            }

            // Only the drop-in created by `acorn down` is removed.
            if (is_file($dropIn) && str_contains((string) file_get_contents($dropIn), DownCommand::DROP_IN_MARKER)) {
                unlink($dropIn);
            }

            $this->laravel->get('events')->dispatch(new MaintenanceModeDisabled());

            $this->components->info('Application is now live.');
        } catch (Exception $e) {
            report($e);

            $this->components->error(sprintf('Failed to disable maintenance mode: %s.', $e->getMessage()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
