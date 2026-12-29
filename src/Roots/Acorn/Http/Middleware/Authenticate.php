<?php

namespace Roots\Acorn\Http\Middleware;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate as BaseAuthenticate;
use Illuminate\Http\Exceptions\OriginMismatchException;
use Illuminate\Http\Request;

class Authenticate extends BaseAuthenticate
{
    /**
     * Determine if the user is logged in to WordPress.
     *
     * Laravel's guards are only used when they're passed to the middleware.
     *
     * @param  Request  $request
     * @return void
     *
     * @throws AuthenticationException
     * @throws OriginMismatchException
     */
    protected function authenticate($request, array $guards)
    {
        if ($guards !== []) {
            parent::authenticate($request, $guards);

            return;
        }

        if (! is_user_logged_in()) {
            throw new AuthenticationException(
                redirectTo: $request->expectsJson() ? null : $this->redirectTo($request) ?? $this->loginUrl($request),
            );
        }

        if (! $request->isMethodSafe() && ! $this->hasTrustedOrigin($request)) {
            throw new OriginMismatchException('Origin mismatch.');
        }
    }

    /**
     * Determine if the request came from this site, or an origin that WordPress allows.
     *
     * The login cookie is also sent with forms on other sites. Origins can be
     * allowed with the `allowed_http_origins` filter.
     */
    protected function hasTrustedOrigin(Request $request): bool
    {
        if ($request->header('Sec-Fetch-Site') === 'same-origin') {
            return true;
        }

        $origin = $request->header('Origin');

        return $origin && ($origin === $request->getSchemeAndHttpHost() || is_allowed_http_origin($origin));
    }

    /**
     * Get the WordPress login URL, which returns to the current page.
     */
    protected function loginUrl(Request $request): string
    {
        return wp_login_url($request->isMethod('GET') ? $request->fullUrl() : '');
    }
}
