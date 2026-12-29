<?php

namespace Roots\Acorn\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Middleware\Authorize as BaseAuthorize;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use WP_Post;
use WP_Term;
use WP_User;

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
            fn ($argument) => match (true) {
                $argument instanceof Model => $argument->getKey(),
                $argument instanceof WP_Post, $argument instanceof WP_User => $argument->ID,
                $argument instanceof WP_Term => $argument->term_id,
                default => $argument,
            },
            $this->getGateArguments($request, $models),
        );

        // WordPress returns null or false for objects that don't exist.
        if (in_array(null, $arguments, true) || in_array(false, $arguments, true)) {
            throw new AuthorizationException();
        }

        if (! current_user_can($ability, ...$arguments)) {
            throw new AuthorizationException();
        }

        return $next($request);
    }
}
