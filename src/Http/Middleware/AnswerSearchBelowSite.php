<?php

declare(strict_types=1);

namespace Capell\Search\Http\Middleware;

use Capell\Search\Support\SearchAddress;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands the search address of a site that stands below a path, such as `/shop/search`, to the search route. That route
 * brings its own checks: the switch, the site and its access, and the limits. Every other address goes on to its page.
 */
final readonly class AnswerSearchBelowSite
{
    public function __construct(private Router $router) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $route = SearchAddress::routeAskedBelowSite($request);

        return $route === null ? $next($request) : $this->router->respondWithRoute($route);
    }
}
