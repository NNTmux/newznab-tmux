<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Release;
use App\Services\AdditionalProcessing\AdditionalCandidateQuery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

class AdditionalCandidateQueryTest extends TestCase
{
    private string $databasePath;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    public function createApplication()
    {
        $this->databasePath = sys_get_temp_dir().'/nntmux-additional-candidate-query-test.sqlite';

        $this->originalEnvironment = [
            'APP_ENV' => getenv('APP_ENV'),
            'DB_CONNECTION' => getenv('DB_CONNECTION'),
            'DB_DATABASE' => getenv('DB_DATABASE'),
        ];

        if (file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        $pdo = new PDO('sqlite:'.$this->databasePath);

        $this->setEnvironmentValue('APP_ENV', 'testing');
        $this->setEnvironmentValue('DB_CONNECTION', 'sqlite');
        $this->setEnvironmentValue('DB_DATABASE', $this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
        ]);

        DB::purge();
        DB::reconnect();

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        if ($this->databasePath !== '' && file_exists($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();

        foreach ($this->originalEnvironment as $key => $value) {
            $this->setEnvironmentValue($key, $value === false ? null : $value);
        }
    }

    public function test_bucket_chars_preserve_alphabetic_guid_buckets(): void
    {
        DB::table('categories')->insert([
            ['id' => 1, 'disablepreview' => 0],
            ['id' => 2, 'disablepreview' => 1],
        ]);

        DB::table('releases')->insert([
            $this->releaseRow(1, '0'),
            $this->releaseRow(2, '9'),
            $this->releaseRow(3, 'a'),
            $this->releaseRow(4, 'a'),
            $this->releaseRow(5, 'f'),
            $this->releaseRow(6, 'b', categoriesId: 2),
        ]);

        $chars = AdditionalCandidateQuery::bucketChars();
        sort($chars);

        $this->assertSame(['0', '9', 'a', 'f'], $chars);
    }

    public function test_bucket_chars_skip_active_claims_but_include_stale_claims(): void
    {
        DB::table('categories')->insert([
            ['id' => 1, 'disablepreview' => 0],
        ]);

        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', claimedAt: now()),
            $this->releaseRow(2, 'b', claimedAt: now()->subSeconds(301)),
            $this->releaseRow(3, 'c'),
        ]);

        $chars = AdditionalCandidateQuery::bucketChars();
        sort($chars);

        $this->assertSame(['b', 'c'], $chars);
    }

    public function test_monitor_builder_can_include_claimed_releases_while_available_builder_excludes_them(): void
    {
        DB::table('categories')->insert([
            ['id' => 1, 'disablepreview' => 0],
        ]);

        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', claimedAt: now()),
            $this->releaseRow(2, 'b'),
        ]);

        $this->assertSame(1, AdditionalCandidateQuery::baseBuilder()->count());
        $this->assertSame(2, AdditionalCandidateQuery::baseBuilder(includeClaimed: true)->count());
    }

    public function test_backlog_counts_are_aggregated_by_bucket_in_one_shape(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([
            $this->releaseRow(1, 'a'),
            $this->releaseRow(2, 'a', claimedAt: now()),
            $this->releaseRow(3, 'b', claimedAt: now()->subSeconds(301)),
        ]);

        $this->assertSame([
            ['bucket' => 'a', 'total' => 2, 'available' => 1],
            ['bucket' => 'b', 'total' => 1, 'available' => 1],
        ], AdditionalCandidateQuery::bucketBacklog());
        $this->assertSame(['total' => 3, 'available' => 2], AdditionalCandidateQuery::backlogCounts());
        $this->assertSame([
            ['bucket' => 'a', 'count' => 1],
            ['bucket' => 'b', 'count' => 1],
        ], AdditionalCandidateQuery::availableBucketCounts());
    }

    public function test_claim_batch_excludes_active_claims_and_recovers_stale_claims(): void
    {
        DB::table('categories')->insert([
            ['id' => 1, 'disablepreview' => 0],
        ]);

        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', postdate: '2026-07-12 10:00:00'),
            $this->releaseRow(2, 'a', postdate: '2026-07-12 09:00:00'),
        ]);

        $first = AdditionalCandidateQuery::claimBatch('a', 1, 'token-one', columns: ['id']);
        $this->assertSame([1], $first->pluck('id')->all());

        $second = AdditionalCandidateQuery::claimBatch('a', 10, 'token-two', columns: ['id']);
        $this->assertSame([2], $second->pluck('id')->all());

        DB::table('releases')
            ->where('id', 1)
            ->update(['additional_pp_claimed_at' => now()->subSeconds(301)]);

        $third = AdditionalCandidateQuery::claimBatch('a', 10, 'token-three', columns: ['id']);
        $this->assertSame([1], $third->pluck('id')->all());
    }

    public function test_claim_batch_returns_the_requested_columns_in_candidate_order_with_the_claim_applied(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', postdate: '2026-07-12 09:00:00'),
            $this->releaseRow(2, 'a', postdate: '2026-07-12 10:00:00'),
            $this->releaseRow(3, 'a', postdate: '2026-07-12 08:00:00'),
        ]);

        $claimed = AdditionalCandidateQuery::claimBatch(
            'a',
            2,
            'token-one',
            columns: ['id', 'guid', AdditionalCandidateQuery::CLAIM_TOKEN_COLUMN],
        );

        $this->assertSame([2, 1], $claimed->pluck('id')->all(), 'Newest release first, as the candidates are ordered.');
        $this->assertSame(
            ['id', 'guid', AdditionalCandidateQuery::CLAIM_TOKEN_COLUMN],
            array_keys($claimed->firstOrFail()->getAttributes()),
        );
        $this->assertSame(['token-one', 'token-one'], $claimed->pluck(AdditionalCandidateQuery::CLAIM_TOKEN_COLUMN)->all());
        $this->assertSame(
            [1 => 'token-one', 2 => 'token-one', 3 => null],
            DB::table('releases')->orderBy('id')->pluck(AdditionalCandidateQuery::CLAIM_TOKEN_COLUMN, 'id')->all(),
        );
    }

    public function test_claim_single_stamps_the_claim_and_returns_only_the_pipeline_columns(): void
    {
        DB::table('releases')->insert($this->releaseRow(1, 'a'));

        $release = AdditionalCandidateQuery::claimSingle(1, 'token-one');

        $this->assertInstanceOf(Release::class, $release);
        $this->assertSame(AdditionalCandidateQuery::RELEASE_COLUMNS, array_keys($release->getAttributes()));
        $this->assertSame('a-guid-1', $release->guid);
        $this->assertSame('token-one', DB::table('releases')->where('id', 1)->value('additional_pp_claim_token'));
        $this->assertNotNull(DB::table('releases')->where('id', 1)->value('additional_pp_claimed_at'));
    }

    public function test_claim_single_refuses_a_release_another_worker_holds(): void
    {
        DB::table('releases')->insert($this->releaseRow(1, 'a', claimedAt: now()));

        $this->assertNull(AdditionalCandidateQuery::claimSingle(1, 'token-two'));
        $this->assertSame('claimed', DB::table('releases')->where('id', 1)->value('additional_pp_claim_token'));
    }

    public function test_releases_stored_without_password_checking_are_claimed_after_the_unknown_ones(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([
            [...$this->releaseRow(1, 'a', postdate: '2026-07-12 10:00:00'), 'passwordstatus' => 0],
            $this->releaseRow(2, 'a', postdate: '2026-07-12 09:00:00'),
            [...$this->releaseRow(3, 'a', postdate: '2026-07-12 11:00:00'), 'passwordstatus' => 1],
            [...$this->releaseRow(4, 'a', postdate: '2026-07-12 12:00:00'), 'passwordstatus' => 0, 'haspreview' => 0],
        ]);

        $this->assertSame(['total' => 2, 'available' => 2], AdditionalCandidateQuery::backlogCounts());
        $this->assertSame(
            [2, 1],
            AdditionalCandidateQuery::claimBatch('a', 10, 'token-one', columns: ['id'])->pluck('id')->all(),
            'Passworded and already processed releases are left alone.',
        );
    }

    public function test_claim_batch_stops_at_the_limit_across_both_password_states(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', postdate: '2026-07-12 09:00:00'),
            [...$this->releaseRow(2, 'a', postdate: '2026-07-12 10:00:00'), 'passwordstatus' => 0],
            [...$this->releaseRow(3, 'a', postdate: '2026-07-12 08:00:00'), 'passwordstatus' => 0],
        ]);

        $claimed = AdditionalCandidateQuery::claimBatch('a', 2, 'token-one', columns: ['id']);

        $this->assertSame([1, 2], $claimed->pluck('id')->all());
        $this->assertNull(DB::table('releases')->where('id', 3)->value('additional_pp_claim_token'));
    }

    public function test_a_failed_release_stored_without_password_checking_is_not_selected_again(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([...$this->releaseRow(1, 'a'), 'passwordstatus' => 0]);

        AdditionalCandidateQuery::markFailed(1);

        $this->assertSame(['total' => 0, 'available' => 0], AdditionalCandidateQuery::backlogCounts());
        $this->assertSame(
            ['passwordstatus' => 0, 'haspreview' => 0],
            (array) DB::table('releases')->where('id', 1)->first(['passwordstatus', 'haspreview']),
        );
    }

    public function test_legacy_archive_delays_do_not_postpone_final_processing(): void
    {
        DB::table('categories')->insert(['id' => 1, 'disablepreview' => 0]);
        DB::table('releases')->insert([
            $this->releaseRow(1, 'a', postdate: '2026-07-12 10:00:00', archiveRetryAt: now()->addDay()),
            $this->releaseRow(2, 'a', postdate: '2026-07-12 09:00:00'),
            $this->releaseRow(3, 'a', postdate: '2026-07-12 08:00:00', archiveRetryAt: now()->subMinute()),
        ]);

        $this->assertSame(['total' => 3, 'available' => 3], AdditionalCandidateQuery::backlogCounts());
        $this->assertSame([1, 2, 3], AdditionalCandidateQuery::claimBatch('a', 10, 'token-one', columns: ['id'])->pluck('id')->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function releaseRow(
        int $id,
        string $leftguid,
        int $categoriesId = 1,
        ?\DateTimeInterface $claimedAt = null,
        string $postdate = '2026-07-12 00:00:00',
        ?\DateTimeInterface $archiveRetryAt = null,
    ): array {
        return [
            'id' => $id,
            'guid' => $leftguid.'-guid-'.$id,
            'leftguid' => $leftguid,
            'passwordstatus' => -1,
            'haspreview' => -1,
            'nzbstatus' => 1,
            'categories_id' => $categoriesId,
            'size' => 2 * 1048576,
            'postdate' => $postdate,
            'additional_pp_claimed_at' => $claimedAt?->format('Y-m-d H:i:s'),
            'additional_pp_claim_token' => $claimedAt === null ? null : 'claimed',
            'archive_retry_at' => $archiveRetryAt?->format('Y-m-d H:i:s'),
        ];
    }

    private function setEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function createSchema(): void
    {

        Schema::dropIfExists('releases');
        Schema::dropIfExists('categories');

        Schema::create('categories', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->boolean('disablepreview')->default(false);
        });

        Schema::create('releases', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->string('guid');
            $table->char('leftguid', 1);
            $table->integer('passwordstatus');
            $table->integer('haspreview');
            $table->integer('nzbstatus');
            $table->unsignedInteger('categories_id');
            $table->unsignedBigInteger('size');
            $table->dateTime('postdate')->nullable();
            $table->string('name')->default('');
            $table->string('searchname')->default('');
            $table->string('fromname')->nullable();
            $table->unsignedInteger('groups_id')->default(0);
            $table->integer('nfostatus')->default(-1);
            $table->float('completion')->default(0);
            $table->unsignedInteger('predb_id')->default(0);
            $table->unsignedInteger('pp_timeout_count')->default(0);
            $table->boolean('isrenamed')->default(false);
            $table->timestamp('additional_pp_claimed_at')->nullable();
            $table->string('additional_pp_claim_token', 64)->nullable();
            $table->timestamp('archive_retry_at')->nullable();
        });
    }
}
