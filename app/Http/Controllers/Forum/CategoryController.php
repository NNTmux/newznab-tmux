<?php

declare(strict_types=1);

namespace App\Http\Controllers\Forum;

use App\Http\Controllers\Controller;
use App\Http\Requests\Forum\CategoryRequest;
use App\Models\Forum\Category;
use App\Services\Forum\CategoryService;
use App\Services\Forum\DiscussionQuery;
use App\Support\Forum\CategoryTreeBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CategoryController extends Controller
{
    public function index(Request $request, CategoryTreeBuilder $tree, DiscussionQuery $query): View
    {
        $categories = Category::query()->orderBy('_lft')->with('latestThread')->get();

        return view('forum.index', [
            'categories' => $tree->build($categories),
            'unreadCategories' => $query->unreadCategories($request->user()),
        ]);
    }

    public function show(Request $request, DiscussionQuery $query, int $category_id, string $category_slug): View|RedirectResponse
    {
        $category = Category::findOrFail($category_id);
        $this->authorize('view', $category);
        if ($category_slug !== $category->slug()) {
            return redirect()->to(url()->query($category->url(), $request->query()));
        }
        $children = Category::where('parent_id', $category_id)->orderBy('_lft')->with('latestThread')->get();
        $threads = $query->threads($request->user())->where('category_id', $category_id)
            ->orderByDesc('pinned')->latest('updated_at')->orderByDesc('id')->paginate(config('forum.per_page'));

        return view('forum.threads', compact('category', 'children', 'threads') + [
            'title' => $category->title,
            'unreadCategories' => $children->isEmpty() ? [] : $query->unreadCategories($request->user()),
        ]);
    }

    public function manage(Request $request): View
    {
        $categories = Category::query()->orderBy('_lft')->get();
        $editing = $request->filled('edit') ? $categories->findOrFail($request->integer('edit')) : new Category;

        return view('forum.manage', compact('categories', 'editing'));
    }

    public function save(CategoryRequest $request, CategoryService $service, ?int $category_id = null): RedirectResponse
    {
        $service->save($category_id, $request->validated());

        return to_route('forum.category.manage')->with('success', __('forum::general.changes_applied'));
    }

    public function reorder(Request $request, CategoryService $service): RedirectResponse
    {
        $data = $request->validate(['id' => 'required|integer|min:1', 'direction' => 'required|in:up,down']);
        $service->reorder((int) $data['id'], $data['direction']);

        return to_route('forum.category.manage');
    }

    public function delete(Request $request, CategoryService $service, int $category_id): RedirectResponse
    {
        $service->delete($category_id, $request->boolean('confirm'));

        return to_route('forum.category.manage')->with('success', __('Category removed.'));
    }
}
