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
        Schema::create('api_token_regenerations', function (Blueprint $table): void {
            $table->id();
            // Only one run can hold the active slot. Completed runs release it by setting NULL.
            $table->boolean('active')->nullable()->unique();
            $table->unsignedInteger('admin_user_id');
            $table->boolean('notify_users');
            $table->unsignedInteger('max_user_id');
            $table->unsignedInteger('last_user_id')->default(0);
            $table->unsignedInteger('total');
            $table->unsignedInteger('regenerated')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('notice_failures')->default(0);
            $table->boolean('retrying')->default(false);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('api_token_regenerations');
    }
};
