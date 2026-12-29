<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\OriginMismatchException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Roots\Acorn\Configuration\Middleware;
use Roots\Acorn\Http\Middleware\Authenticate;
use Roots\Acorn\Http\Middleware\Authorize;
use Roots\Acorn\Tests\Test\TestCase;

use function Roots\Acorn\Tests\mock;

uses(TestCase::class);

beforeEach(function () {
    $this->loggedIn = false;
    $this->capable = false;
    $this->checked = [];

    $this->stub('is_user_logged_in', fn () => $this->loggedIn);
    $this->stub('wp_login_url', fn ($redirect = '') => 'https://example.com/login?to=' . $redirect);
    $this->stub('current_user_can', function (...$arguments) {
        $this->checked[] = $arguments;

        return $this->capable;
    });
    $this->stub('is_allowed_http_origin', fn ($origin) => $origin === 'https://app.example.com' ? $origin : '');

    $this->auth = mock(Factory::class);

    $this->authenticate = fn (Request $request, ...$guards) => (new Authenticate($this->auth))->handle(
        $request,
        fn () => 'passed',
        ...$guards,
    );

    $this->authorize = function (array $parameters, string ...$arguments) {
        $request = Request::create('/');
        $route = new Route('GET', '/', []);
        $route->bind($request);
        array_walk($parameters, fn ($value, $name) => $route->setParameter($name, $value));
        $request->setRouteResolver(fn () => $route);

        return (new Authorize(Mockery::mock(Gate::class)))->handle($request, fn () => 'passed', ...$arguments);
    };
});

it('registers the aliases, which can be replaced', function () {
    expect((new Middleware())->getMiddlewareAliases())
        ->toMatchArray(['auth' => Authenticate::class, 'can' => Authorize::class])
        ->and((new Middleware())->alias(['auth' => 'custom'])->getMiddlewareAliases()['auth'])
        ->toBe('custom');
});

it('lets logged in users through', function () {
    $this->loggedIn = true;

    expect(($this->authenticate)(Request::create('/account')))->toBe('passed');
});

it('sends guests to the login page', function (string $method, string $expected) {
    $request = Request::create('https://example.com/account?tab=1', $method);

    try {
        ($this->authenticate)($request);
        $this->fail('The guest was let through.');
    } catch (AuthenticationException $e) {
        expect($e->redirectTo($request))->toBe($expected);
    }
})->with([
    'and back to the page' => ['GET', 'https://example.com/login?to=https://example.com/account?tab=1'],
    'and not back to a form action' => ['POST', 'https://example.com/login?to='],
]);

it('uses a Laravel guard when one is given', function () {
    $this->loggedIn = true;

    $guard = mock(Guard::class);
    $guard->shouldReceive('check')->andReturn(false);
    $this->auth->shouldReceive('guard')->with('members')->andReturn($guard);

    $request = Request::create('/');

    try {
        ($this->authenticate)($request, 'members');
        $this->fail('The guest was let through.');
    } catch (AuthenticationException $e) {
        expect($e->guards())->toBe(['members'])->and($e->redirectTo($request))->toBeNull();
    }
});

it('only accepts changes from this site and allowed origins', function (
    string $method,
    array $headers,
    bool $accepted,
) {
    $this->loggedIn = true;

    $request = Request::create('https://example.com/events', $method);
    $request->headers->add($headers);

    $accepted || $this->expectException(OriginMismatchException::class);

    expect(($this->authenticate)($request))->toBe('passed');
})->with([
    'same origin' => ['POST', ['Sec-Fetch-Site' => 'same-origin'], true],
    'same origin, older browser' => ['POST', ['Origin' => 'https://example.com'], true],
    'allowed origin' => [
        'POST',
        ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://app.example.com'],
        true,
    ],
    'reading from another site' => ['GET', ['Sec-Fetch-Site' => 'cross-site'], true],
    'another site' => ['POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.test'], false],
    'another site, older browser' => ['DELETE', ['Origin' => 'https://evil.test'], false],
    'another subdomain' => ['POST', ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://x.example.com'], false],
    'opaque origin' => ['POST', ['Origin' => 'null'], false],
    'unknown origin' => ['POST', [], false],
]);

it('checks a capability', function () {
    $this->capable = true;

    expect(($this->authorize)([], 'edit_posts'))
        ->toBe('passed')
        ->and($this->checked)
        ->toBe([['edit_posts']]);
});

it('denies logged in users without the capability', function () {
    $this->loggedIn = true;

    ($this->authorize)([], 'edit_posts');
})->throws(AuthorizationException::class);

it('passes route parameters to the capability check', function () {
    $this->capable = true;

    $model = new class extends Model {
        protected $primaryKey = 'ID';
    };

    ($this->authorize)(['post' => '12'], 'edit_post', 'post');
    ($this->authorize)(['post' => $model->forceFill(['ID' => 34])], 'edit_post', 'post');

    expect($this->checked)->toBe([['edit_post', '12'], ['edit_post', 34]]);
});

it('passes the ID of WordPress objects to the capability check', function (string $class, string $key) {
    $this->capable = true;

    class_exists($class) || eval("class {$class} { public \${$key}; }");

    $object = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $object->{$key} = 12;

    ($this->authorize)(['object' => $object], 'edit_object', 'object');

    expect($this->checked)->toBe([['edit_object', 12]]);
})->with([
    ['WP_Post', 'ID'],
    ['WP_User', 'ID'],
    ['WP_Term', 'term_id'],
]);

it('denies access when the object is missing', function (array $parameters) {
    $this->capable = true;

    expect(fn () => ($this->authorize)($parameters, 'edit_user', 'user'))
        ->toThrow(AuthorizationException::class)
        ->and($this->checked)
        ->toBe([]);
})->with(['no parameter' => [[]], 'null' => [['user' => null]], 'false' => [['user' => false]]]);
