<?php

declare(strict_types=1);

namespace Capell\Search\Support;

use Capell\Core\Exceptions\SiteDomainNotFoundException;
use Capell\Core\Exceptions\UrlSiteDomainNotFoundException;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\SiteDomains\SiteDomainAddressing;
use Capell\Frontend\Facades\Frontend;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Loader\SiteResolver;
use Illuminate\Http\Request;
use Throwable;

/**
 * Where the search of the current site answers. Several sites, or several languages of one, can share a domain and
 * stand below a path of their own, such as `/shop` or `/fr`. Their search stands below that path too, so a visitor
 * stays on the site they search from. A site at the root of its domain keeps the plain address.
 */
final class SearchAddress
{
    private const string RESULTS = 'capell-frontend.search';

    private const string AUTOCOMPLETE = 'capell-frontend.search.autocomplete';

    private const string CLICK = 'capell-frontend.search.click';

    private const string SITE_PATH = 'site_path';

    /** @param array<string, mixed> $parameters */
    public static function results(array $parameters = [], bool $absolute = false): string
    {
        return self::to(self::RESULTS, $parameters, $absolute);
    }

    public static function autocomplete(): string
    {
        return self::to(self::AUTOCOMPLETE, [], false);
    }

    /** One address for the whole domain, which is told the path of the site that was searched. */
    public static function click(): string
    {
        $path = self::sitePath();

        return route(self::CLICK, $path === '' ? [] : [self::SITE_PATH => $path], false);
    }

    /** The address by which the site of a search request is found. Only a click names its site beside its address. */
    public static function ofSite(Request $request): string
    {
        $path = $request->routeIs(self::CLICK) ? $request->query(self::SITE_PATH) : null;

        return is_string($path) ? $request->root() . '/' . ltrim($path, '/') : $request->url();
    }

    /** False for a click that names a path at which no site begins: it belongs to no site, also not to the one at the root. */
    public static function namesSite(Request $request, SiteDomain $domain): bool
    {
        $path = $request->routeIs(self::CLICK) ? $request->query(self::SITE_PATH) : null;

        return $path === null || (is_string($path) && SiteDomainAddressing::normalizePath($domain->path) === $path);
    }

    /** The name of the search route that a request asks for below the path of a site, or null for any other address. */
    public static function routeAskedBelowSite(Request $request): ?string
    {
        foreach ([self::AUTOCOMPLETE, self::RESULTS] as $route) {
            $end = route($route, absolute: false);
            $path = '/' . trim($request->path(), '/');

            // A page of a site can have such an address too: it is search only where the site itself begins just before it.
            if (str_ends_with($path, $end) && $path !== $end && self::siteBeginsAt($request, substr($path, 0, -strlen($end)))) {
                return $route;
            }
        }

        return null;
    }

    private static function siteBeginsAt(Request $request, string $path): bool
    {
        try {
            [, , $domain] = SiteResolver::resolve($request->url(), SiteLoader::getSites());
        } catch (SiteDomainNotFoundException|UrlSiteDomainNotFoundException) {
            return false;
        } catch (Throwable $throwable) {
            // A site that cannot be loaded is a fault to mend. The page that is asked for next answers the visitor.
            report($throwable);

            return false;
        }

        return SiteDomainAddressing::normalizePath($domain->path) === $path;
    }

    /** @param array<string, mixed> $parameters */
    private static function to(string $route, array $parameters, bool $absolute): string
    {
        $path = self::sitePath();
        $address = route($route, $parameters, false);

        return $absolute ? url($path . $address) : $path . $address;
    }

    /** The path the current site stands below, or nothing for a site at the root. Reads loaded data only: Blade asks this. */
    private static function sitePath(): string
    {
        $site = request()->attributes->get('site');
        $site = $site instanceof Site ? $site : Frontend::site();

        $domain = $site instanceof Site && $site->relationLoaded('siteDomain') ? $site->getRelation('siteDomain') : null;
        $path = $domain instanceof SiteDomain ? SiteDomainAddressing::normalizePath($domain->path) : '/';

        return $path === '/' ? '' : $path;
    }
}
