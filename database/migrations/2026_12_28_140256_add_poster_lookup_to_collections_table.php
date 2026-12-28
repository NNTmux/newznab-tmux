<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Bound index size on the ingest path. Queries still compare the full poster.
        DB::statement('ALTER TABLE collections ADD INDEX ix_collections_group_poster_total
            (groups_id, fromname(64), totalfiles), ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE collections DROP INDEX ix_collections_group_poster_total, ALGORITHM=INPLACE, LOCK=NONE');
        }
    }
};
