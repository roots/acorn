<?php

use Illuminate\Config\Repository;
use Illuminate\Console\Application as Artisan;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Roots\Acorn\Application;
use Roots\Acorn\Console\Commands\ComposerMakeCommand;
use Roots\Acorn\Tests\Test\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->make = function (string $options) {
        $namespace = 'App' . uniqid();

        $app = new Application(temp("make_composer/{$namespace}"));
        $app->useNamespace($namespace);
        $app->instance('config', new Repository());

        $artisan = new Artisan($app, new Dispatcher($app), 'testing');
        $artisan->setAutoExit(false);
        $artisan->add(new ComposerMakeCommand(new Filesystem()));
        $artisan->run(new StringInput("make:composer Example {$options}"), new BufferedOutput());

        require $app->path('View/Composers/Example.php');

        return "{$namespace}\\View\\Composers\\Example";
    };
});

afterEach(function () {
    Container::setInstance(null);
});

it('generates a composer with the given views', function (string $options, $views) {
    expect(($this->make)($options)::views())->toBe($views);
})->with([
    'one view' => ['--views=index', ['index']],
    'repeated option' => ['--views=index --views=partials.header', ['index', 'partials.header']],
    'separated list' => ['--views="index partials.header,mail::*"', ['index', 'partials.header', 'mail::*']],
    'quotes and backslashes' => ["--views=\"it's\\\\here\"", ["it's\\here"]],
    'no views' => ['', 'example'],
]);

it('requires a value for --views', function () {
    ($this->make)('--views');
})->throws(RuntimeException::class, 'requires a value');
