<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ReleaseNameFixed;
use App\Models\Category;
use App\Models\Release;
use App\Services\Categorization\CategorizationService;
use App\Services\Categorization\MiscReview;
use App\Services\Categorization\SecondaryCategories;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecategorizeReleaseAfterNameFix
{
    public function __construct(private readonly CategorizationService $categorization) {}

    public function handle(ReleaseNameFixed $event): void
    {
        $release = DB::table('releases')->where('id', $event->releaseId)->first([
            'id',
            'groups_id',
            'fromname',
            'categories_id',
            'iscategorized',
            'name',
            'searchname',
        ]);

        // A later rename owns the category now; categorizing for this event's name would undo it.
        if ($release === null || (string) $release->searchname !== $event->newName) {
            return;
        }

        $result = $this->categorization->determineCategory(
            $release->groups_id,
            $event->newName,
            (string) ($release->fromname ?? $event->poster),
            sourceName: (string) ($release->name ?? ''),
            knownAdult: $release->categories_id >= Category::XXX_ROOT && $release->categories_id <= Category::XXX_OTHER,
        );

        $newCategoryId = (int) ($result['categories_id'] ?? $release->categories_id);
        if (in_array($newCategoryId, MiscReview::CATEGORIES, true)) {
            $files = DB::table('release_files')->where('releases_id', $release->id)->pluck('name')->all();
            if ($files !== []) {
                $newCategoryId = MiscReview::inspect($this->categorization->getPipeline(), $event->newName,
                    $release->groups_id, null, $files, (string) $release->name, (string) $release->fromname)->category ?? $newCategoryId;
            }
        }

        if ((int) $release->categories_id === $newCategoryId && (int) $release->iscategorized === 1) {
            return;
        }

        SecondaryCategories::update(Release::query()->whereKey($release->id)->where('categories_id', $release->categories_id)->where('searchname', $event->newName), [
            'categories_id' => $newCategoryId,
            'iscategorized' => 1,
        ]);

        if (config('nntmux.categorization.log', false)) {
            Log::info('categorization.rename_recategorized', [
                'release_id' => $release->id,
                'old_name' => $event->oldName,
                'new_name' => $event->newName,
                'old_category_id' => $event->oldCategoryId,
                'new_category_id' => $newCategoryId,
            ]);
        }
    }
}
