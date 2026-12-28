<?php

declare(strict_types=1);

use Capell\Search\Http\Controllers\SearchController;
use Capell\Search\Http\Middleware\EnsureSearchEnabled;
use Capell\Search\Http\Middleware\MarkSearchPagesNoindex;
use Capell\Search\Http\Middleware\PrepareSearchPageShell;
use Capell\Search\Http\Middleware\ResolveSearchSite;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::name('capell-frontend.')
    ->middleware(['web', EnsureSearchEnabled::class, ResolveSearchSite::class])
    ->group(function (): void {
        $searchRoutePath = config('capell-search.route_path', 'search');
        $searchRateLimiter = config('capell-search.rate_limiter', 'capell-search-requests');
        $autocompleteRoutePath = config('capell-search.autocomplete.route_path', 'search/autocomplete');
        $autocompleteRateLimiter = config('capell-search.autocomplete.rate_limiter', 'capell-search-autocomplete');
        $clickRoutePath = config('capell-search.click_tracking.route_path', 'search/click');
        $clickRateLimiter = config('capell-search.click_tracking.rate_limiter', 'capell-search-clicks');

        Route::get(is_string($searchRoutePath) ? $searchRoutePath : 'search', SearchController::class)
            ->middleware(['throttle:' . (is_string($searchRateLimiter) ? $searchRateLimiter : 'capell-search-requests'), MarkSearchPagesNoindex::class, PrepareSearchPageShell::class])
            ->name('search');

        Route::get(is_string($autocompleteRoutePath) ? $autocompleteRoutePath : 'search/autocomplete', [SearchController::class, 'autocomplete'])
            ->middleware('throttle:' . (is_string($autocompleteRateLimiter) ? $autocompleteRateLimiter : 'capell-search-autocomplete'))
            ->name('search.autocomplete');

        Route::post(is_string($clickRoutePath) ? $clickRoutePath : 'search/click', [SearchController::class, 'click'])
            ->middleware('throttle:' . (is_string($clickRateLimiter) ? $clickRateLimiter : 'capell-search-clicks'))
            ->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class])
            ->name('search.click');
    });
