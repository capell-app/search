# Changelog

All notable changes to `capell-app/search` will be documented in this file.

## Unreleased

- A theme's search box no longer asks the database whether search is on while a page is drawn, on a site that has the Search package but has not installed it. The start page of the Knowledge theme failed or lost its first section there. Such a site shows no search box, because nothing would answer it.
- The page behind the open search window is dark and no longer blurred, which some devices redraw slowly.
- Search goes by the blocks that a page shows now, the last words of a countdown included once its time has come.
- Requires Capell Frontend 1.0.100 or later. It accepted older versions, which lack a class it uses.
- The search results page opens inside the site: its header, menu, styles and footer, a title, and the language of the address it was asked on. It used to answer with the bare results. It is kept out of search engines and of stored pages. Pages of a German site also open again while Search is installed; they answered with a server error, because Search worded a tool for AI agents differently from Capell.
- Site search follows a record that stays out of lists, such as an unlisted event, also when no extension restricts access. A site without such a record keeps its total and its page numbers.
- Pages with the header search can be stored by HTML Cache again. Search used to call all its output private, which kept every page of the site out of the cache. The keyboard hint on a labelled search button is now set in the browser, and saving the search settings refreshes the stored pages.
- The built-in page index no longer fails with a server error on the second search within a minute under Laravel's default cache setting (`cache.serializable_classes` set to `false`). It is kept as plain values.
- The index is renewed when a widget that shows a page's text expires, starts, is switched on or off, or is deleted.
- Site search no longer finds or quotes a page's text while its container is hidden, and its cached index is renewed when a layout is saved.
- Search settings can be saved when a synonym is stored as a list of phrases, as it is when created from a zero-result search. Current Filament versions refused the save, and older ones could delete every synonym. Several phrases are now shown and typed as comma-separated text.
- Search autocomplete and click tracking on a host whose site cannot be loaded, such as a site with no translation for the domain's language, now report the fault and answer not found. They used to fail the request with a server error.
- Search log hashes no longer fall back to `APP_KEY`. Query, clicked-result and visitor hashes are keyed by `CAPELL_SEARCH_LOG_HASH_SECRET` (visitor hashes may use `visitor_hash_secret`); while it is missing nothing is recorded and the health check says how to fix it. **Upgrade:** set `CAPELL_SEARCH_LOG_HASH_SECRET` before upgrading, or search logging stops until it is set.
- Added `hash_key_id` to search logs, the `search:rehash-logs` command and an upgrade step that re-key retained hashes from their encrypted values after the secret is set or rotated.
- The public search box speaks of the site it searches. It offered "extensions, resources, and media" on every site.
- Legacy plain-text search logs are now redacted (email addresses, long numbers) as well as encrypted, and the health probe writes through the encrypted model.
- Added a configurable per-user/IP rate limiter to the full public search route, closing the expensive unthrottled search-and-log path.

### 2026-06-03

#### Changed

- Rewrote the marketplace summary, package description, and `composer.json` description to lead with the production search value proposition.
- Expanded `marketplace.screenshots` from a single extension card to the existing frontend search, header autocomplete, settings, top-searches, trending-searches, and zero-result insight captures.

#### Fixed

- Replaced the stubbed `SearchHealthCheck` with real diagnostics for the search log table, SearchLog model registration, and log-writing configuration readiness. Added pass and fail coverage.

### Earlier

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
