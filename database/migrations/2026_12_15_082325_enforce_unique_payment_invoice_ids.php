<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'uq_payments_invoice_id';

    public function up(): void
    {
        if (Schema::hasIndex('payments', ['invoice_id'], 'unique')) {
            return;
        }

        if (DB::table('payments')->select('invoice_id')->groupBy('invoice_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate payment invoice IDs require manual reconciliation. No payment records were changed.');
        }

        Schema::table('payments', static function (Blueprint $table): void {
            $table->unique('invoice_id', self::INDEX);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('payments', self::INDEX)) {
            Schema::table('payments', static function (Blueprint $table): void {
                $table->dropUnique(self::INDEX);
            });
        }
    }
};
