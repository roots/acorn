<?php

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Roots\Acorn\Application;
use Roots\Acorn\Bootstrap\LoadConfiguration;
use Roots\Acorn\Console\Commands\ConfigCacheCommand;
use Roots\Acorn\Console\Commands\ConfigClearCommand;
use Roots\Acorn\Console\Kernel;
use Roots\Acorn\Tests\Test\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->isMultisite = true;
    $this->blogId = 1;

    $this->stub('is_multisite', fn () => $this->isMultisite);
    $this->stub('get_current_blog_id', fn () => $this->blogId);

    $this->app = new Application(temp('multisite_config/' . uniqid()));
    $this->cachePath = $this->app->bootstrapPath('cache');

    (new Filesystem())->ensureDirectoryExists($this->cachePath);

    $this->runCommand = function ($command) {
        $command->setLaravel($this->app);

        return $command->run(new ArrayInput([]), new NullOutput());
    };

    // Caches a config holding the table prefix of the current site, like `config/database.php` does.
    $this->cacheConfig = function () {
        $command = new class(new Filesystem()) extends ConfigCacheCommand {
            protected function getFreshConfiguration()
            {
                $id = get_current_blog_id();

                return ['app' => ['env' => 'testing'], 'prefix' => $id === 1 ? 'wp_' : "wp_{$id}_"];
            }
        };

        return ($this->runCommand)($command);
    };
});

afterEach(function () {
    Container::setInstance(null);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
});

it('caches the configuration in a separate file for each site', function () {
    $main = $this->app->getCachedConfigPath();

    $this->blogId = 2;

    expect($this->app->getCachedConfigPath())->not->toBe($main);
});

it('uses the default path on a single site', function () {
    $this->isMultisite = false;

    expect($this->app->getCachedConfigPath())->toBe("{$this->cachePath}/config.php");
});

it('separates sites when the path is set by an environment variable', function () {
    $_ENV['APP_CONFIG_CACHE'] = '/tmp/custom/acorn.cache.php';

    try {
        $main = $this->app->getCachedConfigPath();
        $this->blogId = 2;
        $second = $this->app->getCachedConfigPath();
    } finally {
        unset($_ENV['APP_CONFIG_CACHE']);
    }

    expect($main)->not->toBe($second)->and(dirname($second))->toBe('/tmp/custom')->and($second)->toEndWith('.php');
});

it('keeps the cached configuration of other sites when caching a site', function () {
    ($this->cacheConfig)();
    $main = $this->app->getCachedConfigPath();

    $this->blogId = 2;
    ($this->cacheConfig)();
    $second = $this->app->getCachedConfigPath();

    expect(is_file($main))
        ->toBeTrue()
        ->and((require $main)['prefix'])
        ->toBe('wp_')
        ->and((require $second)['prefix'])
        ->toBe('wp_2_');
});

it('does not load the cached configuration of another site', function () {
    ($this->cacheConfig)();

    $load = function () {
        $app = new Application($this->app->basePath());

        (new class extends LoadConfiguration {
            protected function loadConfigurationFiles($app, $repository)
            {
                $repository->set('prefix', 'uncached');
            }
        })->bootstrap($app);

        return $app->make('config')->get('prefix');
    };

    expect($load())->toBe('wp_');

    $this->blogId = 2;

    expect($load())->toBe('uncached');
});

it('clears the cached configuration of every site', function () {
    ($this->cacheConfig)();
    $this->blogId = 2;
    ($this->cacheConfig)();
    $this->blogId = 1;

    // Left behind by versions that shared one file between sites.
    file_put_contents("{$this->cachePath}/config.php", '<?php return [];');
    file_put_contents("{$this->cachePath}/packages.php", '<?php return [];');
    file_put_contents("{$this->cachePath}/config-custom.php", '<?php return [];');

    ($this->runCommand)(new ConfigClearCommand(new Filesystem()));

    expect(array_values(array_diff(scandir($this->cachePath), ['.', '..'])))->toBe([
        'config-custom.php',
        'packages.php',
    ]);
});

it('keeps extensionless custom paths separate', function () {
    $paths = [];

    foreach (['/tmp/custom/conf', '/tmp/custom/conf.php'] as $path) {
        $_ENV['APP_CONFIG_CACHE'] = $path;
        $paths[] = $this->app->getCachedConfigPath();
    }

    unset($_ENV['APP_CONFIG_CACHE']);

    expect($paths[0])->not->toBe($paths[1]);
});

it('removes the shared configuration of earlier versions when caching a site', function () {
    file_put_contents("{$this->cachePath}/config.php", '<?php return [];');

    ($this->cacheConfig)();

    expect(is_file("{$this->cachePath}/config.php"))
        ->toBeFalse()
        ->and(is_file($this->app->getCachedConfigPath()))
        ->toBeTrue();
});

it('only clears the default file on a single site', function () {
    $this->isMultisite = false;

    file_put_contents("{$this->cachePath}/config.php", '<?php return [];');
    file_put_contents("{$this->cachePath}/config-blog_42.php", '<?php return [];');

    ($this->runCommand)(new ConfigClearCommand(new Filesystem()));

    expect(is_file("{$this->cachePath}/config.php"))
        ->toBeFalse()
        ->and(is_file("{$this->cachePath}/config-blog_42.php"))
        ->toBeTrue();
});

it('only clears the overridden path when an application overrides it', function (bool $isMultisite) {
    $this->isMultisite = $isMultisite;

    $this->app = new class($this->app->basePath()) extends Application {
        public function getCachedConfigPath()
        {
            return $this->bootstrapPath('cache/overridden.php');
        }
    };

    foreach (['overridden', 'config', 'config-blog_1'] as $file) {
        file_put_contents("{$this->cachePath}/{$file}.php", '<?php return [];');
    }

    ($this->runCommand)(new ConfigClearCommand(new Filesystem()));

    expect(is_file("{$this->cachePath}/overridden.php"))
        ->toBeFalse()
        ->and(is_file("{$this->cachePath}/config.php"))
        ->toBeTrue()
        ->and(is_file("{$this->cachePath}/config-blog_1.php"))
        ->toBeTrue();
})->with(['multisite' => true, 'single site' => false]);

it('calls the registered clear command when caching a single site', function () {
    $this->isMultisite = false;

    $command = new class(new Filesystem()) extends ConfigCacheCommand {
        public array $called = [];

        protected function runCommand($command, array $arguments, $output)
        {
            $this->called[] = $command;

            return 0;
        }

        protected function getFreshConfiguration()
        {
            return [];
        }
    };

    ($this->runCommand)($command);

    expect($command->called)->toBe(['config:clear']);
});

it('registers the clear command that handles every site', function () {
    $commands = (new ReflectionClass(Kernel::class))->getDefaultProperties()['commands'];

    expect($commands)
        ->toContain(ConfigClearCommand::class)
        ->not->toContain(\Illuminate\Foundation\Console\ConfigClearCommand::class);
});
