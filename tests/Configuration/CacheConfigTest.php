<?php

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Roots\Acorn\Application;
use Roots\Acorn\Tests\Test\TestCase;

use function Roots\Acorn\Tests\acorn_root;
use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $app = new Application(temp('cache_config/' . uniqid()));
    $app->instance('files', new Filesystem());
    $app->instance('config', new Repository(['cache' => require acorn_root('config/cache.php')]));

    $this->cached = function ($value) use ($app) {
        (new CacheManager($app))->store('file')->put('key', $value);

        return (new CacheManager($app))->store('file')->get('key');
    };
});

afterEach(function () {
    Container::setInstance(null);
});

it('reads collections and WordPress objects from the cache', function (string $class) {
    class_exists($class) || eval("class {$class} { public \$ID = 1; public \$term_id = 1; }");

    $object = (new ReflectionClass($class))->newInstanceWithoutConstructor();

    expect(($this->cached)(new Collection([$object])))->toEqual(new Collection([$object]));
})->with([stdClass::class, Fluent::class, 'WP_Comment', 'WP_Post', 'WP_Term', 'WP_User']);

it('does not read other objects from the cache', function () {
    expect(($this->cached)(new ArrayObject()))->toBeInstanceOf(__PHP_Incomplete_Class::class);
});
