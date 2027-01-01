<section class="search-page w-full max-w-4xl space-y-8 py-6">
    <header class="grid gap-3">
        <p class="text-sm font-medium uppercase">
            {{ __('capell-search::generic.search_label') }}
        </p>
        <h1 class="text-3xl font-semibold">
            {{ __('capell-search::generic.page_title') }}
        </h1>
    </header>

    <x-capell-search::form :query="$query" />

    <x-capell-search::facets :groups="$facetGroups ?? []" />

    <x-capell-search::results
        :click-tracking-tokens="$clickTrackingTokens ?? []"
        :highlighted-results="$highlightedResults ?? null"
        :query="$query"
        :results="$results"
    />
</section>
