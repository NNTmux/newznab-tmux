<?php

declare(strict_types=1);

use Database\Seeders\CollectionRegexesTableSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceStockPatterns(false);
    }

    public function down(): void
    {
        $this->replaceStockPatterns(true);
    }

    private function replaceStockPatterns(bool $rollback): void
    {
        if (! Schema::hasTable('collection_regexes')) {
            return;
        }

        DB::transaction(static function () use ($rollback): void {
            $rows = DB::table('collection_regexes')->lockForUpdate()->get()->keyBy('id');
            foreach (CollectionRegexesTableSeeder::originalRules() as $rule) {
                $old = $rule['regex'];
                $new = CollectionRegexesTableSeeder::updatedPattern($old);
                $row = $rows->get($rule['id']);
                // Compare in PHP because the DB collation may ignore case.
                if ($new === $old || ! $row || $row->group_regex !== $rule['group_regex']
                    || $row->regex !== ($rollback ? $new : $old)) {
                    continue;
                }

                DB::table('collection_regexes')->where('id', $row->id)
                    ->update(['regex' => $rollback ? $old : $new]);
            }
        });
    }
};
