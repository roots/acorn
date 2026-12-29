<?php

use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Roots\Acorn\Application;
use Roots\Acorn\Exceptions\SkipProviderException;
use Roots\Acorn\PackageManifest;
use Roots\Acorn\Tests\Test\Stubs\ApplicationWithFailingBaseProvider;
use Roots\Acorn\Tests\Test\Stubs\BootableServiceProvider;
use Roots\Acorn\Tests\Test\TestCase;

use function Roots\Acorn\Tests\mock;
use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

it('instantiates with custom paths', function () {
    $app = (new Application())->usePaths([
        'app' => $this->fixture('use_paths/app'),
        'config' => $this->fixture('use_paths/config'),
    ]);

    expect($app['path'])->toBe($this->fixture('use_paths/app'));
    expect($app['path.config'])->toBe($this->fixture('use_paths/config'));
});

it('rejects invalid custom path types', function () {
    $app = new Application();

    $app->usePaths([
        'app' => $this->fixture('use_paths/app'),
        'not_a_valid_path_type' => $this->fixture('use_paths/resources/lang'),
    ]);
})->throws(Exception::class);

it('accepts an array of custom paths', function () {
    $app = new Application(temp('base_path'));

    expect($app['path'])->not->toBe($this->fixture('use_paths/app'));
    expect($app['path.lang'])->not->toBe($this->fixture('use_paths/resources/lang'));
    expect($app['path.config'])->not->toBe($this->fixture('use_paths/config'));
    expect($app['path.public'])->not->toBe($this->fixture('use_paths/public'));
    expect($app['path.storage'])->not->toBe($this->fixture('use_paths/storage'));
    expect($app['path.database'])->not->toBe($this->fixture('use_paths/database'));
    expect($app['path.resources'])->not->toBe($this->fixture('use_paths/resources'));
    expect($app['path.bootstrap'])->not->toBe($this->fixture('use_paths/bootstrap'));

    $app->usePaths([
        'app' => $this->fixture('use_paths/app'),
        'lang' => $this->fixture('use_paths/resources/lang'),
        'config' => $this->fixture('use_paths/config'),
        'public' => $this->fixture('use_paths/public'),
        'storage' => $this->fixture('use_paths/storage'),
        'database' => $this->fixture('use_paths/database'),
        'resources' => $this->fixture('use_paths/resources'),
        'bootstrap' => $this->fixture('use_paths/bootstrap'),
    ]);

    expect($app['path'])->toBe($this->fixture('use_paths/app'));
    expect($app['path.lang'])->toBe($this->fixture('use_paths/resources/lang'));
    expect($app['path.config'])->toBe($this->fixture('use_paths/config'));
    expect($app['path.public'])->toBe($this->fixture('use_paths/public'));
    expect($app['path.storage'])->toBe($this->fixture('use_paths/storage'));
    expect($app['path.database'])->toBe($this->fixture('use_paths/database'));
    expect($app['path.resources'])->toBe($this->fixture('use_paths/resources'));
    expect($app['path.bootstrap'])->toBe($this->fixture('use_paths/bootstrap'));
});

it('allows specific paths to be changed', function () {
    $app = new Application(temp('not_a_path'));

    expect($app['path.bootstrap'])->not->toBe($this->fixture('use_paths/bootstrap'));
    $app->useBootstrapPath($this->fixture('use_paths/bootstrap'));
    expect($app['path.bootstrap'])->toBe($this->fixture('use_paths/bootstrap'));

    expect($app['path.config'])->not->toBe($this->fixture('use_paths/config'));
    $app->useConfigPath($this->fixture('use_paths/config'));
    expect($app['path.config'])->toBe($this->fixture('use_paths/config'));

    expect($app['path.public'])->not->toBe($this->fixture('use_paths/public'));
    $app->usePublicPath($this->fixture('use_paths/public'));
    expect($app['path.public'])->toBe($this->fixture('use_paths/public'));

    expect($app['path.resources'])->not->toBe($this->fixture('use_paths/resource'));
    $app->useResourcePath($this->fixture('use_paths/resource'));
    expect($app['path.resources'])->toBe($this->fixture('use_paths/resource'));
});

it('goes down for maintenance when acorn maintenance file exists', function () {
    $app = new Application();

    expect($app->isDownForMaintenance())->toBeFalse();

    $app->useStoragePath($this->fixture('is_down_for_maintenance/storage'));

    expect($app->isDownForMaintenance())->toBeTrue();
});

it('goes down for maintenance when wordpress maintenance file exists', function () {
    $app = new Application();

    expect($app->isDownForMaintenance())->toBeFalse();

    touch(temp('wp/.maintenance'));

    expect($app->isDownForMaintenance())->toBeTrue();
});

it('throws an exception if app namespace cannot be determined', function () {
    (new Application($this->fixture('get_namespace/a_bedrock_site/a_random_library')))->getNamespace();
})->throws(RuntimeException::class);

it('determines namespace based on app composer.json', function () {
    $app = new Application($this->fixture('get_namespace/a_sage_theme'));

    expect($app->getNamespace())->toBe('Sage\\');
});

it('determines namespace based on app ancestor composer.json', function () {
    $app = new Application($this->fixture('get_namespace/a_bedrock_site/a_sage_theme'));

    expect($app->getNamespace())->toBe('Bedrock\\Sage\\');
});

it('allows the app namespace to changed arbitrarily', function () {
    $app = new Application($this->fixture('get_namespace/a_sage_theme'));

    expect($app->getNamespace())->not->toBe('App\\');

    $app->useNamespace('App');

    expect($app->getNamespace())->toBe('App\\');
});

it('makes a thing', function () {
    $app = new Application();

    $app->bind('config', fn () => new ConfigRepository());

    expect($app->make('config'))->toBeInstanceOf(ConfigRepository::class);
});

it('boots a provider', function () {
    $provider = mock(BootableServiceProvider::class)->makePartial();
    $app = new Application();

    $provider->shouldReceive('register', 'boot')->once();

    $app->register($provider);

    $app->boot();
});

it('preserves the original error when a base provider fails during construction with missing cache storage', function () {
    $this->stub('get_option', fn () => []);

    $exception = null;

    try {
        new ApplicationWithFailingBaseProvider(temp('early_provider_failure/missing-storage'));
    } catch (Throwable $e) {
        $exception = $e;
    }

    expect($exception)
        ->toBeInstanceOf(SkipProviderException::class)
        ->and($exception->getMessage())
        ->toContain('the original error')
        ->and($exception->getMessage())
        ->not
        ->toContain('must be present and writable')
        ->and($exception->getPrevious())
        ->toBeInstanceOf(RuntimeException::class)
        ->and($exception->getPrevious()->getMessage())
        ->toBe('the original error');
});

it('preserves the original error when a base provider fails during construction with cache storage present', function () {
    $this->stub('get_option', fn () => []);

    $basePath = temp('early_provider_failure/with-storage');

    mkdir("{$basePath}/storage/framework/cache", 0o777, true);

    $exception = null;

    try {
        new ApplicationWithFailingBaseProvider($basePath);
    } catch (Throwable $e) {
        $exception = $e;
    }

    expect($exception)
        ->toBeInstanceOf(SkipProviderException::class)
        ->and($exception->getMessage())
        ->toContain('the original error')
        ->and($exception->getMessage())
        ->not
        ->toContain('is not instantiable')
        ->and($exception->getPrevious())
        ->toBeInstanceOf(RuntimeException::class)
        ->and($exception->getPrevious()->getMessage())
        ->toBe('the original error');
});

it('gracefully skips a provider that fails to register after initialization', function () {
    $handler = mock(ExceptionHandler::class);
    $manifest = mock(PackageManifest::class);
    $app = new Application();

    $app['env'] = 'not-local-dev';

    $app->singleton(ExceptionHandler::class, fn () => $handler);
    $app->singleton(Illuminate\Foundation\PackageManifest::class, fn () => $manifest);

    $provider = new class($app) extends Illuminate\Support\ServiceProvider {
        public function register()
        {
            throw new RuntimeException('provider failed');
        }
    };

    $handler
        ->shouldReceive('report')
        ->withArgs(fn (SkipProviderException $e) => str_contains($e->getMessage(), 'provider failed'))
        ->once();

    $manifest->shouldReceive('getPackage')->andReturn('');

    expect($app->register($provider))->toBe($provider);
});

it('gracefully skips a provider that fails to boot', function () {
    $handler = mock(ExceptionHandler::class);
    $manifest = mock(PackageManifest::class);
    $app = new Application();

    $app['env'] = 'not-local-dev';

    $app->singleton(ExceptionHandler::class, fn () => $handler);
    $app->singleton(Illuminate\Foundation\PackageManifest::class, fn () => $manifest);

    // the core of this test is to make sure that when a class or function is called that
    // does not exist, things don't blow up.
    $provider = new class($app) extends BootableServiceProvider {
        public function boot()
        {
            new kjo();
        }
    };

    $handler
        ->shouldReceive('report')
        ->withArgs(fn (SkipProviderException $e) => expect($e->getMessage())->toContain('Skipping provider') || true)
        ->once();

    $manifest->shouldReceive('getPackage')->andReturn(get_class($provider));

    $app->register($provider);

    $app->boot();
});

it('gracefully skips a provider that does not exist', function () {
    $handler = mock(ExceptionHandler::class);
    $manifest = mock(PackageManifest::class);
    $app = new Application();

    $app['env'] = 'not-local-dev';

    $app->singleton(ExceptionHandler::class, fn () => $handler);
    $app->singleton(Illuminate\Foundation\PackageManifest::class, fn () => $manifest);

    $handler
        ->shouldReceive('report')
        ->withArgs(fn (SkipProviderException $e) => expect($e->getMessage())->toContain('Skipping provider') || true)
        ->once();

    $manifest->shouldReceive('getPackage')->andReturn(ThisProviderDoesNotExist::class);

    $app->register(ThisProviderDoesNotExist::class);

    $app->boot();
});

it('calls registered callbacks', function () {
    $app = new Application(temp('base_path'));

    mkdir($app->storagePath('framework/cache'), 0o777, true);

    $app->bind('config', fn () => new ConfigRepository());

    $manifest = mock(PackageManifest::class);

    $app->singleton(Illuminate\Foundation\PackageManifest::class, fn () => $manifest);

    $manifest->shouldReceive('providers')->andReturn([]);

    $callback = Mockery::mock(new class {
        public function __invoke(...$args) {}
    });

    $callback->shouldReceive('__invoke')->withArgs([$app])->once();

    $app->registered($callback);

    $app->registerConfiguredProviders();
});

it('calls booting callbacks', function () {
    $app = new Application();

    $callback = Mockery::mock(new class {
        public function __invoke(...$args) {}
    });

    $callback->shouldReceive('__invoke')->withArgs([$app])->once();

    $app->booting($callback);

    $app->boot();
});

it('calls booted callbacks', function () {
    $app = new Application();

    $callback = Mockery::mock(new class {
        public function __invoke(...$args) {}
    });

    $callback->shouldReceive('__invoke')->withArgs([$app])->once();

    $app->booted($callback);

    $app->boot();
});

it('uses custom aliases', function () {
    $app = new Application();

    expect($app->getAlias(Application::class))->toBe('app');
    expect($app->getAlias(PackageManifest::class))->toBe(Illuminate\Foundation\PackageManifest::class);
});
