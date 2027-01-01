@php
    use Capell\FoundationTheme\Support\Themes\ThemeChrome;
    use Capell\Frontend\Actions\GetLayoutContainerWidthAction;
    use Capell\Frontend\Facades\Frontend;

    $theme = Frontend::theme();
    $containerWidth = GetLayoutContainerWidthAction::run();
    // A theme without a header or footer of its own names the class Foundation's wear, as on every other page.
    // A Theme Foundation from before 1.0.67 does not know that class.
    $themeChrome = class_exists(ThemeChrome::class) ? resolve(ThemeChrome::class) : null;
    $shellClass = $themeChrome !== null && method_exists($themeChrome, 'shellClass') ? $themeChrome->shellClass($theme?->key) : null;
    $footerFile = $theme['meta']['footer_file'] ?? 'capell::footer';
@endphp

{{-- The page takes its colours from the theme. The second value is for a theme that names none. --}}
<style>
    .search-layout {
        --search-paper: var(--foundation-page-bg, #ffffff);
        --search-ink: var(--foundation-heading-fg, #111827);
        --search-text: var(--foundation-body-fg, #374151);
        --search-card: var(--foundation-card-bg, #ffffff);
        --search-line: var(--foundation-border, #d1d5db);
        --search-action: var(--foundation-primary-action, #1d4ed8);
        --search-action-ink: var(--foundation-primary-action-fg, #ffffff);
        background: var(--search-paper);
        color: var(--search-text);
    }

    .dark .search-layout {
        --search-paper: var(--foundation-page-bg, #111827);
        --search-ink: var(--foundation-heading-fg, #f9fafb);
        --search-text: var(--foundation-body-fg, #d1d5db);
        --search-card: var(--foundation-card-bg, #1f2937);
        --search-line: var(--foundation-border, #374151);
        --search-action: var(--foundation-primary-action, #93c5fd);
        --search-action-ink: var(--foundation-primary-action-fg, #111827);
    }

    .search-page :is(h1, h2, label, .site-search-results a) {
        color: var(--search-ink);
    }

    .search-page .search-card {
        background: var(--search-card);
        border-color: var(--search-line);
    }

    .search-page .search-facet {
        border-color: var(--search-line);
        color: var(--search-ink);
    }

    .search-page :is(.search-facet:hover, .search-facet--chosen) {
        border-color: var(--search-action);
    }

    .search-page .search-facet--chosen {
        background: var(--search-action);
        color: var(--search-action-ink);
    }

    .search-page mark {
        background: color-mix(in srgb, var(--search-action) 18%, var(--search-card));
        border-radius: 0.2em;
        color: inherit;
        padding-inline: 0.1em;
    }
</style>

<div class="search-layout flex min-h-screen flex-col">
    <a
        class="sr-only"
        href="#main"
    >
        {{ __('capell-frontend::generic.skip_link') }}
    </a>

    @if (! isset($theme['meta']['header']) || $theme['meta']['header'] !== false)
        @if (! empty($theme['meta']['header_file']))
            <x-dynamic-component :component="$theme['meta']['header_file']" />
        @else
            <x-capell::header.index :shell-class="$shellClass" />
        @endif
    @endif

    <main
        id="main"
        @class([
            'search-main relative z-0 flex min-h-full flex-1 flex-col overflow-x-hidden lg:!min-h-0',
            $theme['meta']['main_class'] ?? 'py-6 lg:py-10',
            $containerWidth->getContainerClass(),
        ])
    >
        @include('capell-search::pages.search', [
            'highlightedResults' => $highlightedResults ?? null,
            'query' => $query,
            'results' => $results,
        ])
    </main>

    @if (! isset($theme['meta']['footer']) || $theme['meta']['footer'] !== false)
        @if ($footerFile === 'capell::footer' && $shellClass !== null)
            <x-capell::footer.index :shell-class="$shellClass" />
        @else
            <x-dynamic-component :component="$footerFile" />
        @endif
    @endif
</div>
