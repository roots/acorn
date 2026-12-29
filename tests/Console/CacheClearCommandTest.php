<?php

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Roots\Acorn\Application;
use Roots\Acorn\Console\Commands\CacheClearCommand;
use Roots\Acorn\Tests\Test\TestCase;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->stub('is_multisite', fn () => $this->isMultisite);

    $this->isMultisite = true;
    $this->root = temp('cache_clear/' . uniqid());
    $this->files = new Filesystem();

    foreach (['data/blog_1', 'data/blog_2', 'data/shared', 'locks/blog_1', 'locks/blog_2'] as $directory) {
        $this->files->ensureDirectoryExists("{$this->root}/{$directory}/ab");
        $this->files->put("{$this->root}/{$directory}/ab/item", 'value');
    }

    $this->clear = function (string $command, array $store = []) {
        $app = new Application($this->root);
        $app->instance('config', new Repository([
            'cache' => [
                'default' => 'file',
                'stores' => ['file' => [
                    'driver' => 'file',
                    'path' => "{$this->root}/data/blog_2",
                    'lock_path' => "{$this->root}/locks/blog_2",
                    ...$store,
                ]],
            ],
        ]));
        $app->instance('events', new Dispatcher($app));
        $app->instance('files', $this->files);
        $app->instance('cache', new CacheManager($app));

        $artisan = new Artisan($app, $app['events'], 'testing');
        $artisan->setAutoExit(false);
        $artisan->add($app->make(CacheClearCommand::class));

        return $artisan->run(new StringInput($command), new BufferedOutput());
    };

    $this->item = fn (string $directory) => "{$this->root}/{$directory}/ab/item";
});

it('clears every site on the network', function () {
    expect(($this->clear)('cache:clear --network'))
        ->toBe(0)
        ->and(($this->item)('data/blog_1'))
        ->not->toBeFile()->and(($this->item)('data/blog_2'))
        ->not->toBeFile()->and(($this->item)('data/shared'))->toBeFile();
});

it('only clears the locks of every site with --locks', function () {
    expect(($this->clear)('cache:clear --network --locks'))
        ->toBe(0)
        ->and(($this->item)('locks/blog_1'))
        ->not->toBeFile()->and(($this->item)('locks/blog_2'))
        ->not->toBeFile()->and(($this->item)('data/blog_1'))->toBeFile();
});

it('can clear a site again after clearing the network', function () {
    ($this->clear)('cache:clear --network');
    ($this->clear)('cache:clear --network --locks');

    expect("{$this->root}/data/blog_1")
        ->toBeDirectory()
        ->and("{$this->root}/locks/blog_1")
        ->toBeDirectory()
        ->and(($this->clear)('cache:clear'))
        ->toBe(0)
        ->and(($this->clear)('cache:clear --locks'))
        ->toBe(0);
});

it('clears the other sites when one fails', function () {
    $this->files = new class extends Filesystem {
        public function deleteDirectory($directory, $preserve = false)
        {
            if (str_ends_with($directory, 'blog_1')) {
                throw new UnexpectedValueException('Permission denied');
            }

            return parent::deleteDirectory($directory, $preserve);
        }
    };

    expect(($this->clear)('cache:clear --network'))
        ->toBe(1)
        ->and(($this->item)('data/blog_1'))
        ->toBeFile()
        ->and(($this->item)('data/blog_2'))
        ->not->toBeFile();
});

it('fails when items are left behind', function () {
    $this->files = new class extends Filesystem {
        public function deleteDirectory($directory, $preserve = false)
        {
            return true;
        }
    };

    expect(($this->clear)('cache:clear --network'))->toBe(1);
});

it('leaves other directories alone when a store is not separate for each site', function (
    bool $isMultisite,
    array $store,
) {
    $this->isMultisite = $isMultisite;

    ($this->clear)('cache:clear --network', $store);

    expect(($this->item)('data/blog_1'))->toBeFile()->and(($this->item)('data/blog_2'))->not->toBeFile();
})->with([
    'shared store' => [true, ['per_site' => false]],
    'single site' => [false, []],
]);
