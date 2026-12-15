<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'password_securities';

    private const SECRET = 'google2fa_secret';

    public function up(): void
    {
        $this->convert(true);
    }

    public function down(): void
    {
        $this->convert(false);
    }

    // Run with 2FA writes paused. MySQL DDL commits implicitly, so keep the source
    // until every batch has been verified and allow a failed copy to be resumed.
    private function convert(bool $encrypt): void
    {
        $target = $encrypt ? 'encrypted_secret' : 'plaintext_secret';
        if (! Schema::hasColumn(self::TABLE, $target)) {
            Schema::table(self::TABLE, static function (Blueprint $table) use ($target, $encrypt): void {
                if ($encrypt) {
                    $table->text($target)->nullable();
                } else {
                    $table->string($target)->nullable();
                }
            });
        }

        if (Schema::hasColumn(self::TABLE, self::SECRET)) {
            DB::table(self::TABLE)->select(['id', self::SECRET, $target])->chunkById(250, static function ($rows) use ($target, $encrypt): void {
                foreach ($rows as $row) {
                    $source = $row->{self::SECRET};
                    if ($source === null) {
                        continue;
                    }

                    if ($row->{$target} === null) {
                        $value = $encrypt ? Crypt::encryptString($source) : Crypt::decryptString($source);
                        DB::table(self::TABLE)->where('id', $row->id)->update([$target => $value]);
                    }
                }

                $stored = DB::table(self::TABLE)->whereIn('id', $rows->pluck('id'))->pluck($target, 'id');
                foreach ($rows as $row) {
                    $source = $row->{self::SECRET};
                    $copy = $stored[$row->id];
                    if ($source === null && $copy === null) {
                        continue;
                    }
                    if ($source === null || $copy === null ||
                        ($encrypt ? Crypt::decryptString($copy) !== $source : Crypt::decryptString($source) !== $copy)) {
                        throw new RuntimeException('Two-factor secret verification failed. Original column retained.');
                    }
                }
            });

            Schema::table(self::TABLE, static fn (Blueprint $table) => $table->dropColumn(self::SECRET));
        }

        Schema::table(self::TABLE, static fn (Blueprint $table) => $table->renameColumn($target, self::SECRET));
    }
};
