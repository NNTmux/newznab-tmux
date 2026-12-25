<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('release_categories', function (Blueprint $table): void {
            $table->unsignedInteger('releases_id');
            $table->unsignedInteger('categories_id');
            $table->primary(['releases_id', 'categories_id']);
            $table->index(['categories_id', 'releases_id']);
            $table->foreign('releases_id')->references('id')->on('releases')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_categories');
    }
};
