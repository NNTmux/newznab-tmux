<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string INDEX = 'ix_releases_namefix_queue';

    private const array COLUMNS = ['leftguid', 'predb_id', 'isrenamed', 'id'];

    public function up(): void
    {
        if (! Schema::hasTable('releases')) {
            return;
        }

        foreach (Schema::getIndexes('releases') as $index) {
            if ($index['name'] === self::INDEX || array_slice($index['columns'], 0, count(self::COLUMNS)) === self::COLUMNS) {
                return;
            }
        }

        Schema::table('releases', static function (Blueprint $table): void {
            $table->index(self::COLUMNS, self::INDEX)->inplace()->lock('none');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('releases')) {
            return;
        }

        foreach (Schema::getIndexes('releases') as $index) {
            if ($index['name'] === self::INDEX && $index['columns'] === self::COLUMNS && ! $index['unique']) {
                Schema::table('releases', static function (Blueprint $table): void {
                    $table->dropIndex(self::INDEX);
                });
            }
        }
    }
};
