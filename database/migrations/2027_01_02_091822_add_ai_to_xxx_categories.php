<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // On a fresh install the seeder creates both the parent and its children.
        if (! DB::table('root_categories')->where('id', 6000)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $existing = DB::table('categories')->where('id', 6049)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->root_categories_id !== 6000 || $existing->title !== 'AI') {
                    throw new RuntimeException("Category 6049 is already in use by $existing->title.");
                }

                return;
            }

            DB::table('categories')->insert([
                'id' => 6049, 'title' => 'AI', 'root_categories_id' => 6000, 'status' => 1,
                'description' => 'AI-generated adult content', 'disablepreview' => 0,
                'minsizetoformrelease' => 0, 'maxsizetoformrelease' => 0,
            ]);
        });

        foreach (['header_category_catalog', 'cat_children_6000', md5('6000'), md5('ForApi'), 'api_v1_caps_catalogs', 'api_v2_capabilities_json_v4'] as $key) {
            Cache::forget($key);
        }
    }

    public function down(): void
    {
        // Keep the category as it may predate this migration or have releases and exclusions.
    }
};
