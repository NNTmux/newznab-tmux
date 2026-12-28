<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missed_parts', static function (Blueprint $table): void {
            $table->boolean('storage_failure')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('missed_parts', static function (Blueprint $table): void {
            $table->dropColumn('storage_failure');
        });
    }
};
