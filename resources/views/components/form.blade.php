@props([
    'query' => '',
])

{{-- The colours are written out: a theme's stylesheet holds no classes of this package. --}}
<form
    method="GET"
    action="{{ \Capell\Search\Support\SearchAddress::results() }}"
    role="search"
    class="site-search-form grid gap-3"
>
    <label
        class="text-sm font-semibold"
        for="site-search-query"
    >
        {{ __('capell-search::generic.search_label') }}
    </label>
    <div class="flex flex-col gap-3 sm:flex-row">
        <input
            id="site-search-query"
            type="search"
            name="q"
            value="{{ $query }}"
            placeholder="{{ __('capell-search::generic.search_placeholder') }}"
            style="background-color: var(--foundation-card-bg, #ffffff); border-color: var(--foundation-control-border, #6b7280); color: var(--foundation-body-fg, #1f2937)"
            class="h-12 w-full min-w-0 sm:flex-1 rounded-md border px-4 text-base transition focus:outline-2 focus:outline-offset-2"
        />
        <button
            type="submit"
            style="background-color: var(--foundation-primary-action, #1d4ed8); color: var(--foundation-primary-action-fg, #ffffff)"
            class="inline-flex h-12 shrink-0 items-center justify-center rounded-md px-5 text-sm font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2"
        >
            {{ __('capell-search::button.search') }}
        </button>
    </div>
</form>
