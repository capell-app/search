<?php

declare(strict_types=1);

use Capell\Search\Actions\BuildSearchPageViewDataAction;
use Capell\Search\Actions\RunAutocompleteSearchAction;
use Illuminate\Http\Request;

test('an address that sends the words as a list gets an empty search, not a server error', function (): void {
    $request = Request::create('/search', 'GET', ['q' => ['mugs']]);

    expect(BuildSearchPageViewDataAction::run($request)->query)->toBe('')
        ->and(RunAutocompleteSearchAction::run($request)->results)->toBe([]);
});
