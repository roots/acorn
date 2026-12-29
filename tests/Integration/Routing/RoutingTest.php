<?php

namespace Roots\Acorn\Tests\Integration\Routing;

use GuzzleHttp\Client;

uses(RoutingTestCase::class)->group('integration');

expect()->extend('toHaveBodyClass', function (string $class) {
    preg_match('/<body[^>]*class=["\']([^"\']*)["\']/', $this->value, $matches);
    expect($matches)->toHaveCount(2, 'No body tag with class attribute found');
    expect($matches[1])->toContain($class);

    return $this;
});

it('handles the test route', function () {
    $client = new Client([
        'verify' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/test/');
    expect($response->getStatusCode())->toBe(200);
    expect((string) $response->getBody())->toContain('Howdy');
});

it('does not intercept WordPress admin routes', function () {
    $client = new Client([
        'verify' => false,
        'allow_redirects' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/wp/wp-admin/');
    expect($response->getStatusCode())->toBe(302);
    expect($response->getHeader('Location')[0])->toContain('wp-login.php');
});

it('does not intercept WordPress signup and activation with a custom home route', function (string $path) {
    $this->withRoutes(<<<'PHP'
        <?php

        use Illuminate\Support\Facades\Route;

        Route::get('/', fn() => 'Custom home')->name('home');
        PHP);

    $client = new Client([
        'verify' => false,
        'allow_redirects' => false,
    ]);

    $response = $client->request('GET', "http://web:8080{$path}");
    expect($response->getStatusCode())->toBe(302);
    expect($response->getHeader('Location')[0])->toContain('wp-login.php');
    expect((string) $response->getBody())->not->toContain('Custom home');
})->with([
    '/wp/wp-activate.php?key=test',
    '/wp/wp-signup.php',
]);

it('handles non-existent routes with 404', function () {
    $client = new Client([
        'verify' => false,
        'http_errors' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/non-existent-' . time());
    expect($response->getStatusCode())->toBe(404);
    expect((string) $response->getBody())->toContain('Not Found');
    expect((string) $response->getBody())->toHaveBodyClass('error404');
});

it('handles default homepage', function () {
    $client = new Client([
        'verify' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/');
    expect($response->getStatusCode())->toBe(200);
    expect((string) $response->getBody())->toHaveBodyClass('home');
});

it('handles WordPress REST API routes', function () {
    $client = new Client([
        'verify' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/wp-json/');
    expect($response->getStatusCode())->toBe(200);

    $data = json_decode((string) $response->getBody(), true);
    expect($data)->toHaveKey('name');
    expect($data)->toHaveKey('url');
});

it('handles WordPress search route', function () {
    $client = new Client([
        'verify' => false,
    ]);

    $response = $client->request('GET', 'http://web:8080/search/test/');
    expect($response->getStatusCode())->toBe(200);
    expect((string) $response->getBody())->toHaveBodyClass('search');
});

it('sends the response of middleware that stops a WordPress request', function (
    string $response,
    int $status,
    string $body,
) {
    $this->withRoutes(<<<PHP
        <?php

        class StopRequest
        {
            public function handle()
            {
                {$response}
            }
        }

        app()->handleWordPressRequests();
        app('router')->pushMiddlewareToGroup('wordpress', StopRequest::class);
        PHP);

    $client = new Client(['allow_redirects' => false, 'http_errors' => false]);
    $response = $client->request('GET', 'http://web:8080/');

    expect($response->getStatusCode())
        ->toBe($status)
        ->and((string) $response->getBody())
        ->toContain($body)
        ->not->toContain('</main>');
})->with([
    'redirect' => ['return redirect("/login");', 302, 'Redirecting'],
    'response' => ['return response("Members only", 403);', 403, 'Members only'],
    'exception' => ['abort(403);', 403, 'Forbidden'],
]);

it('renders WordPress when middleware lets the request through', function () {
    $this->withRoutes(<<<'PHP'
        <?php

        class PassRequest
        {
            public function handle($request, $next)
            {
                $response = $next($request);
                $response->headers->set('X-Passed', 'yes');

                return $response;
            }
        }

        app()->handleWordPressRequests();
        app('router')->pushMiddlewareToGroup('wordpress', PassRequest::class);
        PHP);

    $response = (new Client(['http_errors' => false]))->request('GET', 'http://web:8080/');

    expect($response->getStatusCode())
        ->toBe(200)
        ->and($response->getHeaderLine('X-Passed'))
        ->toBe('yes')
        ->and((string) $response->getBody())
        ->toContain('</main>');
});
