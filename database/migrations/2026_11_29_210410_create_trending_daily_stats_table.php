<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-title download totals for one calendar day, kept after the raw `user_downloads`
     * rows are pruned so the trending pages can rank 7 and 30 days. Holds no user ids.
     */
    public function up(): void
    {
        if (Schema::hasTable('trending_daily_stats')) {
            return;
        }

        Schema::create('trending_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->string('media_type', 8);
            $table->unsignedInteger('media_id');
            $table->date('day');
            $table->unsignedInteger('users')->default(0);
            $table->unsignedInteger('downloads')->default(0);
            $table->timestamps();
            $table->unique(['media_type', 'day', 'media_id'], 'ux_trending_daily_stats_title_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trending_daily_stats');
    }
};
