<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ColorScheme;
use App\Http\Controllers\BasePageController;
use App\Http\Requests\Admin\AdminContentListRequest;
use App\Http\Requests\Admin\AdminContentRequest;
use App\Models\Content;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin pages for the `content` table: Homepage blocks and the sidebar's Useful Links.
 *
 * Author stamps: creating, editing and enabling/disabling a row record the acting admin in
 * `created_by` / `updated_by`. Reordering is not an edit and leaves stamps and timestamps alone.
 */
class AdminContentController extends BasePageController
{
    private const ROLE_LABELS = [
        Content::ROLE_EVERYONE => 'Everyone',
        Content::ROLE_LOGGED_IN => 'Logged in Users',
        Content::ROLE_ADMIN => 'Admins',
    ];

    private const STATUS_LABELS = [
        Content::STATUS_ENABLED => 'Enabled',
        Content::STATUS_DISABLED => 'Disabled',
    ];

    /**
     * List content, one group per content type, or the trash when `view=trash`.
     *
     * Rows can only be dragged while the whole list is shown: reorder() needs every row of
     * a group, so a searched or filtered list is rendered without drag handles.
     *
     * @throws \Exception
     */
    public function index(AdminContentListRequest $request): View
    {
        $this->setAdminPrefs();

        $filters = $request->filters();
        $showTrash = $request->showsTrash();
        $hasFilters = array_filter($filters, static fn (string $value): bool => $value !== '') !== [];

        $contentGroups = $showTrash ? collect() : Content::query()
            ->with(['createdByUser', 'updatedByUser'])
            ->filter($filters)
            ->ordered()
            ->get()
            ->groupBy('contenttype')
            ->sortKeys()
            ->map(function (Collection $items, int|string $contentType): array {
                /** @var Collection<int, Content> $items */
                return [
                    'contenttype' => (int) $contentType,
                    'label' => $items->first()?->getContentTypeLabel() ?? 'Unknown',
                    'items' => $items,
                ];
            })
            ->values();

        $this->viewData = array_merge($this->viewData, [
            'contentGroups' => $contentGroups,
            'trashedContent' => $showTrash
                ? Content::onlyTrashed()->with('deletedByUser')->orderByDesc('deleted_at')->orderByDesc('id')->get()
                : collect(),
            'filters' => $filters,
            'hasFilters' => $hasFilters,
            'showTrash' => $showTrash,
            'canReorder' => ! $showTrash && ! $hasFilters,
            'activeCount' => Content::query()->count(),
            'trashCount' => Content::onlyTrashed()->count(),
            'roles' => self::ROLE_LABELS,
            'statuses' => self::STATUS_LABELS,
            'meta_title' => 'Content List',
            'title' => 'Content List',
        ]);

        return view('admin.content.index', $this->viewData);
    }

    /**
     * Show the form for a new content row.
     *
     * @throws \Exception
     */
    public function create(): View
    {
        $this->setAdminPrefs();

        return $this->form(null, 'Add Content');
    }

    public function store(AdminContentRequest $request): RedirectResponse
    {
        $attributes = $request->contentAttributes();
        $adminId = $this->adminId($request);

        $content = Content::query()->create($attributes + [
            'ordinal' => $this->nextBottomOrdinal($attributes['contenttype']),
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);

        return redirect()
            ->route('admin.content.edit', $content)
            ->with('success', 'Content created successfully');
    }

    /**
     * Show the form for an existing content row.
     *
     * @throws \Exception
     */
    public function edit(Content $content): View
    {
        $this->setAdminPrefs();
        $content->load(['createdByUser', 'updatedByUser']);

        return $this->form($content, 'Edit Content');
    }

    public function update(AdminContentRequest $request, Content $content): RedirectResponse
    {
        $content->fill($request->contentAttributes());

        // A row that changes type joins the bottom of its new group.
        if ($content->isDirty('contenttype')) {
            $content->ordinal = $this->nextBottomOrdinal($content->contenttype);
        }

        // Saving an unchanged form is not an edit: the last editor and time stay as they were.
        if ($content->isDirty()) {
            $content->updated_by = $this->adminId($request);
            $content->save();
        }

        return redirect()
            ->route('admin.content.edit', $content)
            ->with('success', 'Content updated successfully');
    }

    /**
     * Enable or disable a content row.
     */
    public function toggleStatus(Request $request, Content $content): RedirectResponse
    {
        $content->status = $content->isActive() ? Content::STATUS_DISABLED : Content::STATUS_ENABLED;
        $content->updated_by = $this->adminId($request);
        $content->save();

        return back()->with('success', $content->isActive() ? 'Content enabled' : 'Content disabled');
    }

    /**
     * Persist a new order for one content type. The payload must name every row of that
     * type exactly once, so a stale or partial list can never renumber the group.
     */
    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'contenttype' => ['required', 'integer'],
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['integer', 'distinct', Rule::exists('content', 'id')->withoutTrashed()],
        ]);

        $contentType = (int) $validated['contenttype'];
        $orderedIds = array_map('intval', $validated['ordered_ids']);
        $expectedIds = Content::query()
            ->where('contenttype', $contentType)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (
            count($orderedIds) !== count($expectedIds)
            || array_diff($orderedIds, $expectedIds) !== []
            || array_diff($expectedIds, $orderedIds) !== []
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Reorder payload must include every content row for the selected group.',
            ], 422);
        }

        // Without timestamps: a reorder would otherwise mark the whole group as just edited.
        Content::withoutTimestamps(function () use ($contentType, $orderedIds): void {
            DB::transaction(function () use ($contentType, $orderedIds): void {
                foreach ($orderedIds as $index => $contentId) {
                    Content::query()
                        ->whereKey($contentId)
                        ->where('contenttype', $contentType)
                        ->update(['ordinal' => $index + 1]);
                }
            });
        });

        // A bulk update fires no model events, so ContentObserver never sees a reorder.
        Cache::forget(Content::USEFUL_LINKS_CACHE_KEY);

        return response()->json([
            'success' => true,
            'message' => 'Content order updated successfully',
        ]);
    }

    /**
     * Move a content row to the trash. The remaining rows keep their ordinals.
     *
     * Trashing is not an edit, so `updated_at` and `updated_by` still describe the last
     * change to the content itself; `deleted_by` records who trashed it.
     */
    public function destroy(Request $request, Content $content): RedirectResponse
    {
        $adminId = $this->adminId($request);

        Content::withoutTimestamps(function () use ($content, $adminId): void {
            // delete() only writes deleted_at, so the stamp needs its own save.
            $content->deleted_by = $adminId;
            $content->save();
            $content->delete();
        });

        return back()->with('success', 'Content moved to trash');
    }

    /**
     * Bring a row back from the trash, at the bottom of its group: the group may have been
     * renumbered while the row was away, so its old ordinal could collide.
     */
    public function restore(Content $content): RedirectResponse
    {
        abort_unless($content->trashed(), 404);

        Content::withoutTimestamps(function () use ($content): void {
            $content->ordinal = $this->nextBottomOrdinal($content->contenttype);
            $content->deleted_by = null;
            $content->restore();
        });

        return back()->with('success', 'Content restored');
    }

    /**
     * Permanently delete a row. Only rows already in the trash can be removed for good.
     */
    public function forceDestroy(Content $content): RedirectResponse
    {
        abort_unless($content->trashed(), 404);

        $content->forceDelete();

        return back()->with('success', 'Content permanently deleted');
    }

    /**
     * Preview of a saved row, trashed ones included, exactly as the site prints it.
     */
    public function showPreview(Request $request, Content $content): JsonResponse
    {
        return $this->previewResponse($request, $content);
    }

    /**
     * Preview of the form as it is filled in right now. Nothing is saved.
     */
    public function preview(AdminContentRequest $request): JsonResponse
    {
        return $this->previewResponse($request, new Content($request->contentAttributes()));
    }

    /**
     * Old bookmark: admin/content-list.
     */
    public function legacyList(): RedirectResponse
    {
        return redirect()->route('admin.content.index');
    }

    /**
     * Old bookmark: admin/content-add, which edited a row when given ?id=N.
     */
    public function legacyForm(Request $request): RedirectResponse
    {
        $contentId = $this->integerInput($request, 'id');

        return $contentId > 0
            ? redirect()->route('admin.content.edit', ['content' => $contentId])
            : redirect()->route('admin.content.create');
    }

    /**
     * @throws \Exception
     */
    private function form(?Content $content, string $title): View
    {
        $this->viewData = array_merge($this->viewData, [
            'content' => $content,
            'contentTypes' => [
                Content::TYPE_USEFUL => 'Useful Link',
                Content::TYPE_INDEX => 'Homepage',
            ],
            'roles' => self::ROLE_LABELS,
            'statuses' => self::STATUS_LABELS,
            'meta_title' => $title,
            'title' => $title,
        ]);

        return view($content === null ? 'admin.content.create' : 'admin.content.edit', $this->viewData);
    }

    /**
     * The preview document, wrapped in JSON so that it can only be shown by a page that puts
     * it into a sandboxed frame; the endpoint itself never serves admin-written HTML as a page.
     *
     * The frame cannot run the theme script, so the caller passes its own theme along.
     */
    private function previewResponse(Request $request, Content $content): JsonResponse
    {
        return response()->json([
            'html' => view('admin.content.preview', [
                'content' => $content,
                'dark' => $request->boolean('dark'),
                'colorScheme' => ColorScheme::fromPreference($this->scalarInput($request, 'scheme'))->value,
            ])->render(),
        ]);
    }

    private function adminId(Request $request): ?int
    {
        $adminId = $request->user()?->getAuthIdentifier();

        return $adminId === null ? null : (int) $adminId;
    }

    /**
     * The ordinal that places a row at the bottom of its content type.
     */
    private function nextBottomOrdinal(int $contentType): int
    {
        $maximumOrdinal = Content::query()
            ->where('contenttype', $contentType)
            ->max('ordinal');

        return $maximumOrdinal === null ? 1 : (int) $maximumOrdinal + 1;
    }
}
