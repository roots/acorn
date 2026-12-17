<?php

use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Roots\Acorn\Application;
use Roots\Acorn\Console\Commands\DownCommand;
use Roots\Acorn\Console\Commands\UpCommand;
use Roots\Acorn\Tests\Test\TestCase;
use Roots\Acorn\View\ViewServiceProvider;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->stub('home_url', fn ($path = '') => 'https://example.test/' . ltrim($path, '/'));
    $this->stub('report', fn () => null);

    $this->flag = ABSPATH . '/.maintenance';
    $this->dropIn = WP_CONTENT_DIR . '/maintenance.php';

    $this->cleanup = function () {
        array_map('unlink', array_filter([$this->flag, $this->dropIn], 'is_file'));
    };

    ($this->cleanup)();

    // An application with an optional theme view at `resources/views`.
    $this->makeApp = function (array $views = []) {
        $base = temp('maintenance/' . uniqid());
        $files = new Filesystem();

        $files->ensureDirectoryExists("{$base}/storage/framework/views");
        $files->ensureDirectoryExists("{$base}/resources/views");

        foreach ($views as $name => $contents) {
            $files->ensureDirectoryExists(dirname("{$base}/resources/views/{$name}"));
            $files->put("{$base}/resources/views/{$name}", $contents);
        }

        $app = new Application($base);
        $app->instance('config', new Repository([
            'view' => [
                'paths' => ["{$base}/resources/views"],
                'compiled' => "{$base}/storage/framework/views",
                'namespaces' => [],
            ],
        ]));
        $app->instance('events', new Dispatcher($app));
        $app->instance('files', $files);
        $app->instance('translator', new Translator(new ArrayLoader(), 'en'));
        $app->singleton(MaintenanceMode::class, FileBasedMaintenanceMode::class);
        $app->register(new ViewServiceProvider($app));

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        return $app;
    };

    $this->run = function (Application $app, string $input) {
        $artisan = new Artisan($app, new Dispatcher($app), 'testing');
        $artisan->setAutoExit(false);
        $artisan->add(new DownCommand());
        $artisan->add(new UpCommand());

        $output = new BufferedOutput();
        $status = $artisan->run(new StringInput($input), $output);

        return [$status, $output->fetch()];
    };

    // Run the generated drop-in in a separate process, like WordPress would.
    $this->serve = function (array $server = []) {
        $script = tempnam(sys_get_temp_dir(), 'acorn') . '.php';
        file_put_contents(
            $script,
            '<?php $_SERVER = array_merge($_SERVER, '
            . var_export($server, true)
            . ');'
            . 'require '
            . var_export($this->dropIn, true)
            . ';',
        );

        $output = shell_exec('php ' . escapeshellarg($script) . ' 2>&1');
        unlink($script);

        return (string) $output;
    };
});

afterEach(fn () => ($this->cleanup)());

it('writes the flag, the drop-in and the down file', function () {
    $app = ($this->makeApp)();

    [$status, $output] = ($this->run)($app, 'down');

    expect($status)
        ->toBe(0)
        ->and($output)
        ->toContain('Application is now in maintenance mode.')
        ->and($this->flag)
        ->toBeFile()
        ->and($this->dropIn)
        ->toBeFile()
        ->and($app->storagePath('framework/down'))
        ->toBeFile()
        ->and(file_get_contents($this->dropIn))
        ->toContain(DownCommand::DROP_IN_MARKER)
        ->and($app->isDownForMaintenance())
        ->toBeTrue();
});

it('writes an `$upgrading` timestamp that WordPress treats as maintenance mode', function () {
    ($this->run)(($this->makeApp)(), 'down');

    $time = time();
    $script = tempnam(sys_get_temp_dir(), 'acorn') . '.php';
    file_put_contents(
        $script,
        '<?php function wp_check() { global $upgrading; require '
        . var_export($this->flag, true)
        . '; return $upgrading; } $upgrading = null; echo wp_check();',
    );

    // Included from the CLI, where maintenance mode is skipped.
    expect((int) shell_exec('php ' . escapeshellarg($script)))->toBe(0);

    // Evaluated like a web request would, with the CLI check removed.
    $web = str_replace("in_array(PHP_SAPI, ['cli', 'phpdbg'], true)", 'false', file_get_contents($this->flag));
    file_put_contents($this->flag, $web);

    expect((int) shell_exec('php ' . escapeshellarg($script)))->toBeGreaterThanOrEqual($time);

    unlink($script);
});

it('renders views in order of priority', function (array $views, string $args, string $expected) {
    $app = ($this->makeApp)($views);

    ($this->run)($app, "down {$args}");

    expect(file_get_contents($this->dropIn))->toContain($expected);
})->with([
    'acorn default' => [[], '', 'Briefly unavailable for scheduled maintenance'],
    'theme errors.503' => [['errors/503.blade.php' => 'Theme 503'], '', 'Theme 503'],
    'theme maintenance' => [
        ['errors/503.blade.php' => 'Theme 503', 'maintenance.blade.php' => 'Theme maintenance'],
        '',
        'Theme maintenance',
    ],
    '--render' => [
        ['maintenance.blade.php' => 'Theme maintenance', 'custom.blade.php' => 'Custom'],
        '--render=custom',
        'Custom',
    ],
]);

it('serves the rendered view with the status and headers', function () {
    ($this->run)(($this->makeApp)([
        'maintenance.blade.php' => 'Back soon',
    ]), 'down --retry=60 --refresh=15 --status=502');

    $contents = file_get_contents($this->dropIn);

    // Headers can't be read back from the CLI, so check the generated values.
    expect(($this->serve)(['REQUEST_URI' => '/about']))
        ->toBe('Back soon')
        ->and($contents)
        ->toContain("'retry' => 60")
        ->toContain("'refresh' => '15'")
        ->toContain("'status' => 502");
});

it('serves JSON to requests that expect it', function () {
    ($this->run)(($this->makeApp)(), 'down');

    expect(($this->serve)(['REQUEST_URI' => '/', 'HTTP_ACCEPT' => 'application/json']))
        ->toBe('{"message":"Service Unavailable"}');
});

it('redirects other paths when `--redirect` is used', function () {
    ($this->run)(($this->makeApp)(['maintenance.blade.php' => 'Back soon']), 'down --redirect=/status');

    expect(file_get_contents($this->dropIn))
        ->toContain("'redirect' => '/status'")
        ->and(($this->serve)(['REQUEST_URI' => '/status']))
        ->toBe('Back soon')
        ->and(($this->serve)(['REQUEST_URI' => '/about']))
        ->toBe('');
});

it('stores only the hash of the secret', function () {
    [, $output] = ($this->run)(($this->makeApp)(), 'down --secret=open-sesame');

    $flag = file_get_contents($this->flag);

    expect($output)
        ->toContain('https://example.test/open-sesame')
        ->and($flag)
        ->toContain(hash('sha256', 'open-sesame'))
        ->and($flag)
        ->not->toContain('open-sesame')->and(file_get_contents($this->dropIn))
        ->not->toContain('open-sesame');
});

it('generates a secret with `--with-secret`', function () {
    [, $output] = ($this->run)(($this->makeApp)(), 'down --with-secret');

    preg_match('~\[https://example.test/(\w+)\]~', $output, $match);

    expect($match[1] ?? '')
        ->toHaveLength(16)
        ->and(file_get_contents($this->flag))
        ->toContain(hash('sha256', $match[1]));
});

it('does not overwrite a drop-in it did not create', function () {
    file_put_contents($this->dropIn, '<?php // Someone else');

    [$status, $output] = ($this->run)(($this->makeApp)(), 'down');

    expect($status)
        ->toBe(1)
        ->and($output)
        ->toContain("wasn't created by Acorn")
        ->and($this->flag)
        ->not
        ->toBeFile()
        ->and(file_get_contents($this->dropIn))
        ->toBe('<?php // Someone else');
});

it('updates the options when already down', function () {
    $app = ($this->makeApp)();

    ($this->run)($app, 'down');

    [, $output] = ($this->run)($app, 'down --retry=30');

    expect($output)
        ->toContain('Maintenance mode options updated.')
        ->and(file_get_contents($this->dropIn))
        ->toContain("'retry' => 30");
});

it('removes everything on `up`', function () {
    $app = ($this->makeApp)();

    ($this->run)($app, 'down');

    [$status, $output] = ($this->run)($app, 'up');

    expect($status)
        ->toBe(0)
        ->and($output)
        ->toContain('Application is now live.')
        ->and($this->flag)
        ->not->toBeFile()->and($this->dropIn)
        ->not->toBeFile()->and($app->storagePath('framework/down'))
        ->not->toBeFile()->and($app->isDownForMaintenance())->toBeFalse();
});

it('brings the site up when only `.maintenance` exists', function () {
    file_put_contents($this->flag, '<?php $upgrading = time();');

    [, $output] = ($this->run)(($this->makeApp)(), 'up');

    expect($output)->toContain('Application is now live.')->and($this->flag)->not->toBeFile();
});

it('leaves a drop-in it did not create on `up`', function () {
    file_put_contents($this->flag, '<?php $upgrading = time();');
    file_put_contents($this->dropIn, '<?php // Someone else');

    ($this->run)(($this->makeApp)(), 'up');

    expect($this->flag)->not->toBeFile()->and($this->dropIn)->toBeFile();
});

it('reports when the application is already up', function () {
    [$status, $output] = ($this->run)(($this->makeApp)(), 'up');

    expect($status)->toBe(0)->and($output)->toContain('Application is already up.');
});

it('lets visitors with the secret cookie bypass maintenance mode', function () {
    ($this->run)(($this->makeApp)(), 'down --secret=open-sesame');

    // Evaluate `.maintenance` like a web request, where the CLI check doesn't apply.
    $flag = str_replace("in_array(PHP_SAPI, ['cli', 'phpdbg'], true)", 'false', file_get_contents($this->flag));
    $web = temp('maintenance/' . uniqid()) . '.maintenance.php';
    file_put_contents($web, $flag);

    $check = function (array $server, array $cookie = []) use ($web) {
        $script = $web . '.check.php';
        file_put_contents(
            $script,
            '<?php $_SERVER = '
            . var_export($server, true)
            . '; $_COOKIE = '
            . var_export($cookie, true)
            . ';'
            . 'function wp_check() { global $upgrading; require '
            . var_export($web, true)
            . '; return $upgrading; }'
            . 'echo "upgrading:" . wp_check();',
        );

        return (string) shell_exec('php ' . escapeshellarg($script));
    };

    $key = hash('sha256', 'open-sesame');
    $expires = time() + 3600;
    $cookie = fn (string $mac, int $expires) => base64_encode(json_encode(['expires_at' => $expires, 'mac' => $mac]));

    // Without the cookie the site stays down.
    expect($check(['REQUEST_URI' => '/']))
        ->toMatch('/^upgrading:\d{10}$/')
        // A valid cookie bypasses it.
        ->and($check(['REQUEST_URI' => '/'], ['acorn_maintenance' => $cookie(
            hash_hmac('sha256', (string) $expires, $key),
            $expires,
        )]))
        ->toBe('upgrading:0')
        // A forged or expired cookie doesn't.
        ->and($check(['REQUEST_URI' => '/'], ['acorn_maintenance' => $cookie(
            hash_hmac('sha256', (string) $expires, 'wrong'),
            $expires,
        )]))
        ->toMatch('/^upgrading:\d{10}$/')
        ->and($check(['REQUEST_URI' => '/'], ['acorn_maintenance' => $cookie(
            hash_hmac('sha256', (string) (time() - 1), $key),
            time() - 1,
        )]))
        ->toMatch('/^upgrading:\d{10}$/')
        // Visiting the secret path ends the request (with a redirect) instead of continuing.
        ->and($check(['REQUEST_URI' => '/open-sesame']))
        ->toBe('')
        ->and($check(['REQUEST_URI' => '/other']))
        ->toMatch('/^upgrading:\d{10}$/');
});
