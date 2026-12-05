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

it('clears every site on the network', function () {
    $root = temp('cache_clear/' . uniqid());
    $files = new Filesystem();

    foreach (['blog_1', 'blog_2', 'shared'] as $directory) {
        $files->ensureDirectoryExists("{$root}/data/{$directory}/ab");
        $files->put("{$root}/data/{$directory}/ab/item", 'value');
    }

    $app = new Application($root);
    $app->instance('config', new Repository([
        'cache' => [
            'default' => 'file',
            'stores' => ['file' => [
                'driver' => 'file',
                'path' => "{$root}/data/blog_2",
                'lock_path' => "{$root}/locks/blog_2",
            ]],
        ],
    ]));
    $app->instance('events', new Dispatcher($app));
    $app->instance('files', $files);
    $app->instance('cache', new CacheManager($app));

    $artisan = new Artisan($app, $app['events'], 'testing');
    $artisan->setAutoExit(false);
    $artisan->add($app->make(CacheClearCommand::class));

    expect($artisan->run(new StringInput('cache:clear --network'), new BufferedOutput()))
        ->toBe(0)
        ->and("{$root}/data/blog_1")
        ->not->toBeDirectory()->and("{$root}/data/blog_2")
        ->not->toBeDirectory()->and("{$root}/data/shared/ab/item")->toBeFile();
});
