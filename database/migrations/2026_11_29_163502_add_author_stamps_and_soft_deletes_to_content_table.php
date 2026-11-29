<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who created, last edited and trashed a content row (users.id, null for rows that
     * predate this migration), and deleted_at so a deleted row can be restored.
     */
    public function up(): void
    {
        Schema::table('content', function (Blueprint $table): void {
            if (! Schema::hasColumn('content', 'created_by')) {
                $table->unsignedInteger('created_by')->nullable();
            }

            if (! Schema::hasColumn('content', 'updated_by')) {
                $table->unsignedInteger('updated_by')->nullable();
            }

            if (! Schema::hasColumn('content', 'deleted_at')) {
                $table->softDeletes();
            }

            if (! Schema::hasColumn('content', 'deleted_by')) {
                $table->unsignedInteger('deleted_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('content', function (Blueprint $table): void {
            $table->dropColumn(['created_by', 'updated_by', 'deleted_at', 'deleted_by']);
        });
    }
};
