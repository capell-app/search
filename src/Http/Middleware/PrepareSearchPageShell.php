<?php

declare(strict_types=1);

namespace Capell\Search\Http\Middleware;

use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Exceptions\LayoutNotFoundException;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Frontend\Actions\AssertPublicRenderContractAction;
use Capell\Frontend\Actions\CompleteLivewireRuntimeAction;
use Capell\Frontend\Actions\PrepareFrontendRenderAction;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\FrontendWork;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Kernel\FrontendKernel;
use Capell\Frontend\Support\Kernel\FrontendKernelSteps;
use Capell\Frontend\Support\Kernel\Steps\PageResolveStep;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\State\FrontendState;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Prepares the site, language, layout and theme of the results page the way Core
 * prepares them for a page of the site, so the results get its header, menu,
 * styles and footer. The results page has no record, so a page that is never
 * saved stands in for it.
 */
final readonly class PrepareSearchPageShell
{
    /** Only the areas round the results come from the layout, never the content of its pages. */
    private const array CHROME_AREAS = ['header', 'footer'];

    /** Nothing that the check for Capell's own traces looks for is shorter than this. */
    private const int SHORTEST_TYPED_WORDS = 5;

    public function __construct(
        private FrontendState $state,
        private FrontendLocaleScope $localeScope,
        private Pipeline $pipeline,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // The results answer one visitor's words, so no page cache may keep them.
        PrivateFrontendResponse::mark($request);

        $this->localeScope->restore();
        $this->state->reset();

        try {
            try {
                $result = new FrontendKernel($this->pipeline, $this->steps(), $this->state)->bootstrap($request);
            } catch (LayoutNotFoundException) {
                // A site without any layout has no header and footer to give. The visitor still gets the results.
                return PrivateFrontendResponse::applyHeaders($next($request));
            }

            if ($result->isRedirect() && $result->redirect instanceof Response) {
                return $result->redirect;
            }

            if ($result->isError()) {
                throw new HttpException($result->error->status ?? Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $this->prepareResources();

            $response = $next($request);
            CompleteLivewireRuntimeAction::run($response);
            AssertPublicRenderContractAction::run($this->withoutTheVisitorsWords($request, $response));

            return PrivateFrontendResponse::applyHeaders($response);
        } finally {
            $this->localeScope->restore();
        }
    }

    /** @return list<callable|string> */
    private function steps(): array
    {
        return array_map(
            fn (callable|string $step): callable|string => $step === PageResolveStep::class ? $this->standInPage(...) : $step,
            array_values(FrontendKernelSteps::configured()),
        );
    }

    private function standInPage(FrontendWork $work, Closure $next): mixed
    {
        $title = (string) __('capell-search::generic.page_title');
        $page = new Page(['name' => $title, 'meta' => ['robots' => ['noindex', 'follow']]]);
        // The header and footer keep their language menu under the id of the page. No page has a
        // negative id, and one for each site keeps the menus of two sites apart.
        $page->setAttribute('id', -1 * ($work->state->site()->id ?? 0));
        $translation = new Translation(['title' => $title]);
        $language = $work->state->language();

        if ($language instanceof Language) {
            $translation->setAttribute('language_id', $language->getKey());
            $translation->setRelation('language', $language);
        }

        $page->setRelation('blueprint', Blueprint::query()->where('type', BlueprintSubjectEnum::Page)->default()->first())
            ->setRelation('layout', null)
            ->setRelation('site', $work->state->site())
            ->setRelation('translation', $translation)
            ->setRelation('translations', $page->newCollection([$translation]))
            ->setRelation('pageUrl', null)
            ->setRelation('pageUrls', $page->newCollection());

        $work->state->withPage($page);

        return $next($work);
    }

    /**
     * The page repeats what the visitor typed: in the box, above the results and in the links to
     * more results. Those words are theirs, so the check for Capell's own traces reads a copy
     * without them. A visitor who types such a word gets results, not a server error.
     */
    private function withoutTheVisitorsWords(Request $request, Response $response): Response
    {
        $content = $response->getContent();
        $forms = [];

        foreach ($this->typedIn($request->query->all()) as $words) {
            if (mb_strlen($words) >= self::SHORTEST_TYPED_WORDS) {
                array_push($forms, e($words), e(rawurlencode($words)), e(urlencode($words)));
            }
        }

        if (! is_string($content) || $forms === []) {
            return $response;
        }

        $inspected = clone $response;
        // A space, so that the words on either side never join into something that is looked for.
        $inspected->setContent(str_ireplace($forms, ' ', $content));

        return $inspected;
    }

    /**
     * Every name and value of the address, also those inside a list: the links to more results repeat them all.
     *
     * @param  array<array-key, mixed>  $query
     * @return list<string>
     */
    private function typedIn(array $query): array
    {
        $typed = [];

        foreach ($query as $name => $value) {
            $typed[] = (string) $name;

            if (is_array($value)) {
                array_push($typed, ...$this->typedIn($value));
            } elseif (is_scalar($value)) {
                $typed[] = (string) $value;
            }
        }

        return $typed;
    }

    private function prepareResources(): void
    {
        $layout = $this->state->layout();

        if ($layout instanceof Layout) {
            $layout = clone $layout;
            $layout->setAttribute('containers', array_filter(
                is_array($layout->containers) ? $layout->containers : [],
                static fn (mixed $container, int|string $name): bool => in_array($name, self::CHROME_AREAS, true)
                    || in_array(data_get($container, 'meta.area'), self::CHROME_AREAS, true),
                ARRAY_FILTER_USE_BOTH,
            ));
            $this->state->withLayout($layout);
        }

        PrepareFrontendRenderAction::run($this->state, new FrontendRenderContextData(
            page: $this->state->page(),
            site: $this->state->site(),
            language: $this->state->language(),
            layout: $layout,
            theme: $this->state->theme(),
        ));
    }
}
