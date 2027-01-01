@props([
    'dialogId' => 'site-header-search-dialog',
    'triggerLabel' => __('capell-search::generic.search_label'),
    'triggerClass' => null,
    'showTriggerLabel' => false,
])

<div class="site-header-search relative flex items-center justify-end lg:ml-2">
    <x-capell-search::header.search-trigger
        :dialog-id="$dialogId"
        :label="$triggerLabel"
        :class="$triggerClass"
        :show-label="$showTriggerLabel"
    />
</div>

<x-capell-search::header.search-dialog :dialog-id="$dialogId" />

{{-- The search box that a menu behind a button starts with. The theme shows it there, and only there. --}}
<form
    method="GET"
    action="{{ \Capell\Search\Support\SearchAddress::results() }}"
    role="search"
    class="site-menu-search relative hidden w-full"
    data-menu-search
>
    <input
        type="search"
        name="q"
        required
        aria-label="{{ __('capell-search::generic.search_label') }}"
        placeholder="{{ __('capell-search::generic.search_placeholder') }}"
        class="h-11 w-full min-w-0 rounded-md border bg-transparent ps-4 pe-12 text-base"
    />
    <button
        type="submit"
        class="absolute inset-y-0 end-0 flex w-11 cursor-pointer items-center justify-center"
        aria-label="{{ __('capell-search::button.search') }}"
    >
        @svg('heroicon-o-magnifying-glass', 'h-5 w-5')
    </button>
</form>
