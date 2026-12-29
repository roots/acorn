<?php

namespace Roots\Acorn\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Middleware\Authorize as BaseAuthorize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Authorize extends BaseAuthorize
{
    /**
     * Determine if the user has a WordPress capability.
     *
     * Route parameters can be passed to capabilities that check an object,
     * like `can:edit_post,post`.
     *
     * @param  Request  $request
     * @param  string  $ability
     * @param  string  ...$models
     * @return mixed
     *
     * @throws AuthorizationException
     */
    public function handle($request, Closure $next, $ability, ...$models)
    {
        $arguments = array_map(
            fn ($argument) => $argument instanceof Model ? $argument->getKey() : $argument,
            $this->getGateArguments($request, $models),
        );

        // WordPress would check the global post in place of a missing one.
        if (in_array(null, $arguments, true) || ! current_user_can($ability, ...$arguments)) {
            throw new AuthorizationException();
        }

        return $next($request);
    }
}
