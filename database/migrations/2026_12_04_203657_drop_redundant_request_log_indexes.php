<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops indexes on the API request and download logs that every insert maintains
 * for nothing: `userid` is the leading column of the (users_id, timestamp) index,
 * and nothing writes or reads `hosthash`. `user_requests` takes one insert per API
 * or RSS request.
 *
 * Installs have drifted: `hosthash`, `releaseid` and the second unique index on
 * `movieinfo.imdbid` only exist on older databases. An index is dropped only when
 * it has exactly the expected columns and, where one is named, the index that
 * covers it exists.
 */
return new class extends Migration
{
    /**
     * Table => redundant index => its columns and the index that covers it (null: the column is unused).
     *
     * @var array<string, array<string, array{columns: list<string>, covered_by: string|null}>>
     */
    private const array REDUNDANT_INDEXES = [
        'user_requests' => [
            'userid' => ['columns' => ['users_id'], 'covered_by' => 'ix_user_requests_users_timestamp'],
            'hosthash' => ['columns' => ['hosthash'], 'covered_by' => null],
        ],
        'user_downloads' => [
            'userid' => ['columns' => ['users_id'], 'covered_by' => 'ix_user_downloads_users_timestamp'],
            'hosthash' => ['columns' => ['hosthash'], 'covered_by' => null],
            'releaseid' => ['columns' => ['releases_id'], 'covered_by' => 'ix_user_downloads_releases_id'],
        ],
        'movieinfo' => [
            'imdbid' => ['columns' => ['imdbid'], 'covered_by' => 'ix_movieinfo_imdbid'],
        ],
    ];

    /**
     * Indexes that the repository schema defines, restored by down() when missing.
     * Legacy indexes that only exist on older installs are not restored.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const array RESTORABLE_INDEXES = [
        'user_requests' => ['userid' => ['users_id']],
        'user_downloads' => ['userid' => ['users_id']],
    ];

    public function up(): void
    {
        foreach (self::REDUNDANT_INDEXES as $table => $candidates) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = collect(Schema::getIndexes($table))->keyBy('name');
            $indexesToDrop = [];

            foreach ($candidates as $name => $candidate) {
                $index = $existing->get($name);

                if ($index !== null && $index['columns'] === $candidate['columns'] && $this->isCovered($index, $candidate, $existing->all())) {
                    $indexesToDrop[$name] = (bool) $index['unique'];
                }
            }

            if ($indexesToDrop === []) {
                continue;
            }

            if ($this->isMysqlFamily()) {
                // One in-place ALTER; LOCK=NONE makes MariaDB refuse rather than block writes.
                DB::statement(sprintf(
                    'ALTER TABLE `%s` %s, ALGORITHM=INPLACE, LOCK=NONE',
                    $this->qualifiedTable($table),
                    implode(', ', array_map(
                        static fn (string $name): string => sprintf('DROP INDEX `%s`', $name),
                        array_keys($indexesToDrop),
                    )),
                ));

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($indexesToDrop): void {
                foreach ($indexesToDrop as $name => $unique) {
                    $unique ? $blueprint->dropUnique($name) : $blueprint->dropIndex($name);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::RESTORABLE_INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $missing = array_filter(
                $indexes,
                static fn (string $name): bool => ! Schema::hasIndex($table, $name),
                ARRAY_FILTER_USE_KEY,
            );

            if ($missing === []) {
                continue;
            }

            if ($this->isMysqlFamily()) {
                $clauses = [];
                foreach ($missing as $name => $columns) {
                    $clauses[] = sprintf(
                        'ADD INDEX `%s` (%s)',
                        $name,
                        implode(', ', array_map(static fn (string $column): string => "`{$column}`", $columns)),
                    );
                }

                DB::statement(sprintf(
                    'ALTER TABLE `%s` %s, ALGORITHM=INPLACE, LOCK=NONE',
                    $this->qualifiedTable($table),
                    implode(', ', $clauses),
                ));

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $name => $columns) {
                    $blueprint->index($columns, $name);
                }
            });
        }
    }

    /**
     * A unique index is only covered by a unique index on the very same columns;
     * any other index is covered by one that starts with its columns.
     *
     * @param  array{columns: list<string>, unique: bool}  $index
     * @param  array{columns: list<string>, covered_by: string|null}  $candidate
     * @param  array<string, array{columns: list<string>, unique: bool}>  $existing
     */
    private function isCovered(array $index, array $candidate, array $existing): bool
    {
        if ($candidate['covered_by'] === null) {
            return ! $index['unique'];
        }

        $covering = $existing[$candidate['covered_by']] ?? null;

        if ($covering === null) {
            return false;
        }

        if ($index['unique']) {
            return $covering['unique'] && $covering['columns'] === $index['columns'];
        }

        return array_slice($covering['columns'], 0, count($index['columns'])) === $index['columns'];
    }

    private function isMysqlFamily(): bool
    {
        return in_array(DB::getDriverName(), ['mariadb', 'mysql'], true);
    }

    private function qualifiedTable(string $table): string
    {
        return str_replace('`', '``', DB::getTablePrefix().$table);
    }
};
