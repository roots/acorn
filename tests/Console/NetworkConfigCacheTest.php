<?php

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Roots\Acorn\Application;
use Roots\Acorn\Console\Commands\ConfigCacheCommand;
use Roots\Acorn\Console\Commands\OptimizeCommand;
use Roots\Acorn\Tests\Test\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->isMultisite = true;

    $this->stub('is_multisite', fn () => $this->isMultisite);
    $this->stub('get_current_blog_id', fn () => 1);
    $this->stub('get_current_network_id', fn () => 1);
    $this->sitesQuery = null;
    $this->stub('get_sites', fn ($query) => (
        ($this->sitesQuery = $query)
            ? [
                (object) ['blog_id' => '1', 'domain' => 'example.com', 'path' => '/'],
                (object) ['blog_id' => '2', 'domain' => 'example.com', 'path' => '/two/'],
                (object) ['blog_id' => '3', 'domain' => 'example.com:8080', 'path' => '/three/'],
            ] : []
    ));

    $GLOBALS['wpdb'] = new class {
        public function get_blog_prefix($id)
        {
            return $id === 1 ? 'wp_' : "wp_{$id}_";
        }

        public function get_var($query)
        {
            return str_contains($query, 'wp_2_options') ? 'https://example.com/two' : 'http://example.com';
        }
    };

    $this->app = new Application(temp('network_config/' . uniqid()));

    // Runs `config:cache` with the results of the processes it would launch.
    $this->cache = function (array $results = [], array $input = ['--network' => true]) {
        $command = new class(new Filesystem()) extends ConfigCacheCommand {
            public array $results = [];
            public array $launched = [];

            protected function canLaunchCommands(): bool
            {
                return true;
            }

            protected function launchForSite(string $command, string $url): object
            {
                // WP-CLI outputs the command that's being run with `--debug`.
                $debug = "Debug: {$command}\n";
                $command = str_starts_with($command, 'eval ') ? 'probe' : $command;
                $this->launched[] = "{$command} {$url}";

                [$code, $output] = $this->results["{$command} {$url}"] ?? [0, ''];

                return (object) ['stdout' => $debug . $output, 'stderr' => '', 'return_code' => $code];
            }

            protected function runCommand($command, array $arguments, $output)
            {
                return 0;
            }

            protected function getFreshConfiguration()
            {
                $this->launched[] = 'in process';

                return [];
            }
        };

        $command->results = $results;
        $command->setLaravel($this->app);
        (new Filesystem())->ensureDirectoryExists($this->app->bootstrapPath('cache'));

        $status = $command->run(new ArrayInput($input), $output = new BufferedOutput());

        return [$status, $output->fetch(), $command->launched];
    };
});

afterEach(function () {
    unset($GLOBALS['wpdb']);
    Container::setInstance(null);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
});

it('caches the configuration of each site in its own process', function () {
    [$status, , $launched] = ($this->cache)();

    expect($status)
        ->toBe(0)
        ->and($launched)
        ->toBe([
            'acorn config:cache http://example.com/',
            'acorn config:cache https://example.com/two/',
            'acorn config:cache http://example.com:8080/three/',
        ]);
});

it('continues and fails when a site fails', function () {
    [$status, $output, $launched] = ($this->cache)([
        'acorn config:cache http://example.com/' => [1, 'Error: Something broke.'],
    ]);

    expect($status)
        ->toBe(1)
        ->and($output)
        ->toContain('Something broke.')
        ->and($launched)
        ->toContain('acorn config:cache http://example.com:8080/three/');
});

it('asks for every active site on the current network', function () {
    ($this->cache)();

    expect($this->sitesQuery)->toBe([
        'network_id' => 1,
        'number' => 0,
        'archived' => 0,
        'spam' => 0,
        'deleted' => 0,
    ]);
});

it('skips sites that load without Acorn', function () {
    [$status, $output] = ($this->cache)([
        'acorn config:cache https://example.com/two/' => [1, "Error: 'acorn' is not a registered wp command."],
        'probe https://example.com/two/' => [0, "Notice: Error: harmless\nacorn:missing"],
    ]);

    expect($status)->toBe(0)->and($output)->toContain('SKIPPED');
});

it('does not skip sites without a clear answer', function (int $code, string $answer) {
    [$status, $output] = ($this->cache)([
        'acorn config:cache https://example.com/two/' => [1, 'Theme bootstrap failed'],
        'probe https://example.com/two/' => [$code, $answer],
    ]);

    expect($status)->toBe(1)->and($output)->toContain('Theme bootstrap failed')->not->toContain('SKIPPED');
})->with([
    'fatal error' => [255, ''],
    'failed to load' => [1, 'Theme bootstrap failed'],
    'failed after answering' => [1, 'acorn:missing'],
    'no answer' => [0, ''],
    'Acorn is loaded' => [0, 'acorn:loaded'],
]);

it('requires WP-CLI', function () {
    $command = new class(new Filesystem()) extends ConfigCacheCommand {
        protected function canLaunchCommands(): bool
        {
            return false;
        }
    };
    $command->setLaravel($this->app);

    expect($command->run(new ArrayInput(['--network' => true]), $output = new BufferedOutput()))
        ->toBe(1)
        ->and($output->fetch())
        ->toContain('requires WP-CLI');
});

it('supports commands that do not define the option', function () {
    $command = new class extends OptimizeCommand {
        protected function configure(): void
        {
            //
        }

        protected function getOptimizeTasks()
        {
            return $this->cachesNetworkConfiguration() ? ['network'] : [];
        }
    };
    $command->setLaravel($this->app);

    expect($command->run(new ArrayInput([]), new BufferedOutput()))->toBe(0);
});

it('caches the current site in process without the option or on a single site', function (
    bool $isMultisite,
    array $input,
) {
    $this->isMultisite = $isMultisite;

    [$status, , $launched] = ($this->cache)([], $input);

    expect($status)->toBe(0)->and($launched)->toBe(['in process']);
})->with([
    'without the option' => [true, []],
    'single site' => [false, ['--network' => true]],
]);

it('optimizes shared files once and the configuration of every site', function (
    array $input,
    array $expected,
    int $status,
) {
    $command = new class extends OptimizeCommand {
        public array $called = [];

        protected function commandExists($command)
        {
            return true;
        }

        protected function runCommand($command, array $arguments, $output)
        {
            $this->called[] = trim($command . ' ' . implode(' ', array_keys($arguments)));

            return $arguments ? 1 : 0;
        }
    };

    $command->setLaravel($this->app);

    expect($command->run(new ArrayInput($input), new BufferedOutput()))
        ->toBe($status)
        ->and(array_slice($command->called, 0, count($expected)))
        ->toBe($expected)
        ->and(array_filter($command->called, fn ($name) => str_starts_with($name, 'config')))
        ->toHaveCount(count(preg_grep('/^config/', $expected)));
})->with([
    'network' => [['--network' => true], ['config:cache --network', 'event:cache', 'route:cache', 'view:cache'], 1],
    'current site' => [[], ['config:cache', 'event:cache', 'route:cache', 'view:cache'], 0],
    'network without config' => [
        ['--network' => true, '--except' => 'config'],
        ['event:cache', 'route:cache', 'view:cache'],
        0,
    ],
]);
