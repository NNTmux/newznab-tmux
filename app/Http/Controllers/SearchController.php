<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\ReleaseSearchService;
use App\Services\Search\Contracts\SearchServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SearchController extends BasePageController
{
    private SearchServiceInterface $searchService;

    private ReleaseSearchService $releaseSearchService;

    private ReleaseBrowseService $releaseBrowseService;

    public function __construct(
        SearchServiceInterface $searchService,
        ReleaseSearchService $releaseSearchService,
        ReleaseBrowseService $releaseBrowseService
    ) {
        parent::__construct();
        $this->searchService = $searchService;
        $this->releaseSearchService = $releaseSearchService;
        $this->releaseBrowseService = $releaseBrowseService;
    }

    /**
     * @throws \Exception
     */
    public function search(Request $request): mixed
    {
        $advanced = $request->input('search_type') === 'adv';
        $ordering = $this->releaseBrowseService->getBrowseOrdering();
        $orderBy = $this->resolveOrderBy($request, $ordering);
        $categoryIds = $this->resolveCategoryIdsFromRequest($request);
        $filters = $this->filters($request, $advanced);
        $terms = array_filter([
            'searchname' => $filters['search'],
            'name' => $filters['searchadvsubject'],
            'filename' => $filters['searchadvfilename'],
            'fromname' => $filters['searchadvposter'],
        ], static fn (string $value): bool => $value !== '');

        $error = $advanced ? $this->filterError($filters) : null;
        if ($terms === [] && ($request->has('search') || array_filter($filters, static fn (string $value): bool => $value !== '') !== [])) {
            $error = $advanced
                ? 'Enter a release name, subject, filename or poster to search.'
                : 'Enter a release name to search.';
        }

        $results = null;
        if ($terms !== [] && $error === null) {
            $page = $this->resolvePage($request);
            $perPage = (int) config('nntmux.items_per_page');
            $rows = $this->releaseSearchService->search(
                searchArr: $terms,
                groupName: $filters['group'] === '' ? -1 : $filters['group'],
                sizeFrom: -1,
                sizeTo: -1,
                daysNew: $filters['minage'] === '' ? -1 : (int) $filters['minage'],
                daysOld: $filters['maxage'] === '' ? -1 : (int) $filters['maxage'],
                offset: $this->paginationOffset($page, $perPage),
                limit: $perPage,
                orderBy: $orderBy,
                excludedCats: $this->userdata->categoryexclusions ?? [],
                type: $advanced ? 'advanced' : 'basic',
                cat: $categoryIds,
                minSize: (int) $filters['minsize'] * 1048576,
                maxSize: (int) $filters['maxsize'] * 1048576,
            );
            $results = $this->paginate($rows ?? [], $rows[0]->_totalrows ?? 0, $perPage, $page, $request->url(), $request->query());
        }

        return view('search.index', array_merge($this->viewData, [
            'advanced' => $advanced,
            'filters' => $filters,
            'filterError' => $error,
            'selectedCategory' => $categoryIds === [-1] ? '' : implode(',', $categoryIds),
            'ordering' => $ordering,
            'orderBy' => $orderBy,
            'results' => $results,
            'meta_title' => $advanced ? 'Advanced search' : 'Search releases',
            'spellSuggestion' => $results !== null && $results->total() <= 3
                ? $this->resolveSpellSuggestion($filters['search'])
                : null,
            'autocompleteEnabled' => $this->searchService->isAutocompleteEnabled(),
        ]));
    }

    /**
     * Normalize bookmarked URLs and the current form into the same editable fields.
     *
     * @return array<string, string>
     */
    private function filters(Request $request, bool $advanced): array
    {
        $search = $this->scalarInput($request, 'search');
        if (! $advanced) {
            foreach (['subject', 'id'] as $alias) {
                if ($request->filled($alias)) {
                    $search = $this->scalarInput($request, $alias);
                    break;
                }
            }
        }

        $filters = [
            'search' => $advanced && ! $request->has('search') ? $this->scalarInput($request, 'searchadvr') : $search,
        ];
        foreach ([
            'searchadvsubject' => 'searchadvsubject',
            'searchadvfilename' => 'searchadvfilename',
            'searchadvposter' => 'searchadvposter',
            'group' => 'searchadvgroups',
            'minage' => 'searchadvdaysnew',
            'maxage' => 'searchadvdaysold',
            'minsize' => 'searchadvsizefrom',
            'maxsize' => 'searchadvsizeto',
        ] as $key => $legacy) {
            $value = $advanced ? $this->scalarInput($request, $key) : '';
            if ($advanced && $key !== $legacy && ! $request->has($key)) {
                $value = $this->scalarInput($request, $legacy);
                if ($key === 'minsize' || $key === 'maxsize') {
                    $value = (string) (ReleaseSearchService::SIZE_BUCKETS_MB[$value] ?? '');
                } elseif ($value === '-1') {
                    $value = '';
                }
            }
            $filters[$key] = $value;
        }

        return $filters;
    }

    /** @param  array<string, string>  $filters */
    private function filterError(array $filters): ?string
    {
        $validator = Validator::make($filters, [
            'minage' => ['integer', 'min:0', 'max:999999'],
            'maxage' => ['integer', 'min:0', 'max:999999'],
            'minsize' => ['integer', 'min:0', 'max:'.intdiv(PHP_INT_MAX, 1048576)],
            'maxsize' => ['integer', 'min:1', 'max:'.intdiv(PHP_INT_MAX, 1048576)],
        ], [], ['minage' => 'minimum age', 'maxage' => 'maximum age', 'minsize' => 'minimum size', 'maxsize' => 'maximum size']);
        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        foreach (['age', 'size'] as $field) {
            $min = $filters['min'.$field];
            $max = $filters['max'.$field];
            if ($min !== '' && $max !== '' && (int) $min > (int) $max) {
                return 'Minimum '.$field.' must be less than or equal to maximum '.$field.'.';
            }
        }

        return null;
    }

    /**
     * @return array<int>
     */
    private function resolveCategoryIdsFromRequest(Request $request): array
    {
        $raw = $this->scalarInput($request, 't', $this->scalarInput($request, 'searchadvcat'));

        if ($raw === '' || $raw === '-1') {
            return [-1];
        }

        $categoryIds = [];
        foreach (explode(',', $raw) as $categoryId) {
            $categoryId = trim($categoryId);
            if (preg_match('/^-?\d+$/', $categoryId) === 1) {
                $categoryIds[] = (int) $categoryId;
            }
        }

        return $categoryIds === [] ? [-1] : array_values(array_unique($categoryIds));
    }

    private function resolveSpellSuggestion(string $searchQuery): ?string
    {
        if ($searchQuery === '' || ! $this->searchService->isSuggestEnabled()) {
            return null;
        }

        $suggestions = $this->searchService->suggest($searchQuery);
        if ($suggestions === []) {
            return null;
        }

        usort($suggestions, static fn (array $a, array $b): int => (int) $b['docs'] <=> (int) $a['docs']);

        return $suggestions[0]['suggest'] !== $searchQuery ? $suggestions[0]['suggest'] : null;
    }
}
