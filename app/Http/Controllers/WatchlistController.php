<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\WatchlistType;
use App\Models\WatchlistItem;
use App\Services\Releases\ReleaseBrowseService;
use App\Services\Releases\WatchlistReleaseQuery;
use App\Services\WatchlistService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WatchlistController extends BasePageController
{
    public function __construct(
        private readonly WatchlistService $watchlist,
        private readonly WatchlistReleaseQuery $query,
        private readonly ReleaseBrowseService $browse,
    ) {
        parent::__construct();
    }

    public function index(Request $request): View
    {
        $showReleases = $request->routeIs('watchlist.releases');
        $allowed = $this->watchlist->allowedTypes($this->userdata);
        $filter = WatchlistType::tryFrom($this->scalarInput($request, 'type'));
        abort_if(! $allowed || ($filter && ! in_array($filter, $allowed, true)), 403);
        $types = $filter ? [$filter] : $allowed;
        $perPage = max(1, (int) config('nntmux.items_per_page'));
        $page = min($this->resolvePage($request), intdiv(PHP_INT_MAX, $perPage));
        $counts = $this->watchlist->counts($this->userdata, $allowed);
        $data = $this->viewData + compact('allowed', 'filter', 'counts') + [
            'title' => 'Watchlist',
            'meta_title' => 'Watchlist',
            'showReleases' => $showReleases,
        ];

        if ($showReleases) {
            $ordering = $this->browse->getBrowseOrdering();
            $results = $this->query->page($this->userdata->id, $types, (array) $this->userdata->categoryexclusions,
                $this->resolveOrderBy($request, $ordering), $page, $perPage);

            return view('watchlist.index', $data + compact('ordering', 'results'));
        }

        $search = mb_substr(trim($this->scalarInput($request, 'q')), 0, 255);
        $items = $this->watchlist->titles($this->userdata, $types, $perPage, $page, $search);
        $categories = [];
        foreach ($types as $type) {
            $categories += $this->watchlist->categories($type);
        }

        return view('watchlist.index', $data + compact('items', 'categories', 'search'));
    }

    public function create(Request $request, WatchlistType $type, string $identifier): View|RedirectResponse
    {
        if ($this->item($type, $identifier)) {
            return redirect()->route('watchlist.edit', [$type, $identifier, 'from' => $this->localReturnUrl($request, '/watchlist')]);
        }

        return $this->form($request, $type, $identifier);
    }

    public function store(Request $request, WatchlistType $type, string $identifier): RedirectResponse
    {
        $this->authorizeTarget($type, $identifier);
        $this->watchlist->add($this->userdata, $type, $identifier, $this->selected($request, $type, true));

        return redirect()->route('watchlist');
    }

    public function edit(Request $request, WatchlistType $type, string $identifier): View
    {
        $item = $this->item($type, $identifier);
        abort_if($item === null, 404);

        return $this->form($request, $type, $identifier, $item);
    }

    public function update(Request $request, WatchlistType $type, string $identifier): RedirectResponse
    {
        $item = $this->item($type, $identifier);
        abort_if($item === null, 404);
        $item->update(['categories' => $this->selected($request, $type, false)]);

        return redirect()->to($this->localReturnUrl($request, '/watchlist'));
    }

    public function destroy(Request $request, WatchlistType $type, string $identifier): RedirectResponse
    {
        $this->item($type, $identifier)?->delete();

        return redirect()->to($this->localReturnUrl($request, '/watchlist'));
    }

    private function authorizeTarget(WatchlistType $type, string $identifier): void
    {
        abort_unless(in_array($type, $this->watchlist->allowedTypes($this->userdata), true), 403);
        abort_if(trim($identifier, '0') === '' || strlen($identifier) > 100, 404);
    }

    private function item(WatchlistType $type, string $identifier): ?WatchlistItem
    {
        $this->authorizeTarget($type, $identifier);

        return $this->watchlist->find($this->userdata, $type, $identifier);
    }

    private function form(Request $request, WatchlistType $type, string $identifier, ?WatchlistItem $item = null): View
    {
        $title = $this->watchlist->title($type, $identifier);
        $categories = $this->watchlist->categories($type, ! $item);

        return view('watchlist.form', $this->viewData + [
            'title' => 'Watchlist',
            'meta_title' => 'Watchlist',
            'media' => $type,
            'identifier' => $identifier,
            'itemTitle' => $title->title,
            'type' => $item ? 'edit' : 'add',
            'cat_ids' => array_keys($categories),
            'cat_names' => $categories,
            'cat_selected' => $item?->categories ? explode('|', $item->categories) : [],
            'from' => $this->localReturnUrl($request, '/watchlist'),
        ]);
    }

    private function selected(Request $request, WatchlistType $type, bool $adding): ?string
    {
        $allowed = $this->watchlist->categories($type, $adding);
        $data = $request->validate([
            'category' => ['sometimes', 'array'],
            'category.*' => ['required', 'integer', Rule::in(array_keys($allowed))],
        ]);
        $ids = array_unique(array_map('intval', $data['category'] ?? []));
        sort($ids);

        return $ids ? implode('|', $ids) : null;
    }
}
