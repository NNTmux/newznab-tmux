<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array PLATFORMS = [1150 => 'Nintendo Switch', 1160 => 'Xbox Series X/S', 1190 => 'PS5'];

    public function up(): void
    {
        // A fresh schema has a foreign key but no roots until DatabaseSeeder runs.
        if (! DB::table('root_categories')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $existing = DB::table('categories')->whereIn('id', array_keys(self::PLATFORMS))
                ->lockForUpdate()->get()->keyBy('id');
            foreach (self::PLATFORMS as $id => $title) {
                $row = $existing->get($id);
                if ($row !== null) {
                    if ((int) $row->root_categories_id !== 1000 || $row->title !== $title) {
                        throw new RuntimeException("Category $id is already in use by $row->title.");
                    }

                    continue;
                }
                DB::table('categories')->insert([
                    'id' => $id, 'title' => $title, 'root_categories_id' => 1000, 'status' => 1,
                    'description' => null, 'disablepreview' => 0, 'minsizetoformrelease' => 0, 'maxsizetoformrelease' => 0,
                ]);
            }
        });

        foreach (['header_category_catalog', 'cat_children_1000', md5('1000'), md5('ForApi'), 'api_v1_caps_catalogs', 'api_v2_capabilities_json_v4'] as $key) {
            Cache::forget($key);
        }
    }

    public function down(): void
    {
        // Keep rows that may predate this migration or now have releases and user exclusions.
    }
};
