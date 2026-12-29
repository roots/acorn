<?php

/**
 * Bootstrap an application that has no storage directory of its own.
 *
 * Runs in a separate process since `WP_CONTENT_DIR` can't be redefined between tests.
 *
 * Usage: php fallback_storage_path.php <base-path> <content-path> [<option>=<value>...]
 *
 * Options:
 *  - debug: enable `WP_DEBUG`
 *  - constant: value for the `ACORN_STORAGE_PATH` constant
 *  - storage: storage path passed to a second `withPaths()` call, as done after `Application::configure()`
 *
 * Prints the resolved storage path, any PHP warnings, and the exception as JSON.
 */

use Illuminate\Config\Repository;
use Roots\Acorn\Application;
use Roots\Acorn\Bootstrap\RegisterFacades;
use Roots\Acorn\Configuration\ApplicationBuilder;

require __DIR__ . '/../../../vendor/autoload.php';

function get_theme_file_path($path = '')
{
    return '/nonexistent-theme/' . $path;
}

function get_template_directory()
{
    return '/nonexistent-theme';
}

function get_stylesheet_directory()
{
    return '/nonexistent-theme';
}

function get_option($option)
{
    return [];
}

function apply_filters($hook, $value)
{
    return $value;
}

parse_str(implode('&', array_slice($argv, 3)), $options);

define('WP_CONTENT_DIR', $argv[2]);
define('WP_PLUGIN_DIR', $argv[2] . '/plugins');
define('WP_DEBUG', isset($options['debug']));

if (isset($options['constant'])) {
    define('ACORN_STORAGE_PATH', $options['constant']);
}

$warnings = [];
$exception = null;

set_error_handler(function ($level, $message) use (&$warnings) {
    if (error_reporting() & $level) {
        $warnings[] = $message;
    }

    return true;
});

$app = new Application($argv[1]);
$app->instance('config', new Repository());

try {
    $builder = (new ApplicationBuilder($app))->withPaths();

    if (isset($options['storage'])) {
        $builder->withPaths(storage: $options['storage']);
    }

    $app->bootstrapWith([RegisterFacades::class]);
} catch (Throwable $e) {
    $exception = ['class' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode(['storage' => $app->storagePath(), 'warnings' => $warnings, 'exception' => $exception]);
