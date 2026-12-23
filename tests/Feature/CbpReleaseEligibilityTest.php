<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\CollectionFileCheckStatus;
use App\Enums\ConfigurationDomain;
use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\CollectionHandler;
use App\Services\Binaries\HeaderStorageService;
use App\Services\CollectionsCleaningService;
use App\Services\ReleaseProcessingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

class CbpReleaseEligibilityTest extends TestCase
{
    protected bool $ownsTables = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDatabase();
        $this->travelTo(now()->startOfSecond());
        config(['nntmux.echocli' => false]);
        $this->createTables();
    }

    protected function configureDatabase(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
    }

    protected function tearDown(): void
    {
        if ($this->ownsTables) {
            foreach (['parts', 'binaries', 'collection_groups', 'collections'] as $table) {
                Schema::dropIfExists($table);
            }
        }
        parent::tearDown();
    }

    public function test_duplicate_ingestion_does_not_postpone_unknown_file_count_collection(): void
    {
        $storage = $this->storage();
        $headers = [$this->header(1, 1), $this->header(2, 2)];
        $group = ['id' => 1, 'name' => 'alt.test'];
        $this->assertSame([], $storage->store($headers, $group));
        $createdAt = now()->subHours(3)->format('Y-m-d H:i:s');
        DB::table('collections')->update(['dateadded' => $createdAt, 'added' => $createdAt, 'last_seen_at' => $createdAt]);

        $this->assertSame([], $storage->store($headers, $group));
        $this->assertSame(0, (int) DB::table('collections')->value('totalfiles'));
        $this->assertGreaterThan($createdAt, DB::table('collections')->value('last_seen_at'));
        $this->process(1);

        $collection = DB::table('collections')->first();
        $this->assertSame(CollectionFileCheckStatus::Sized->value, (int) $collection->filecheck);
        $this->assertSame(1, (int) $collection->totalfiles);
        $this->assertSame(200, (int) $collection->filesize);
        $this->assertSame($createdAt, $collection->dateadded);
        $this->assertSame(2, DB::table('parts')->count());
    }

    public function test_delay_boundary_original_timestamp_precedence_and_group_isolation(): void
    {
        $cutoff = now()->subHours(2);
        $eligible = $this->collection(1, $cutoff->copy()->subSecond()->format('Y-m-d H:i:s'));
        $boundary = $this->collection(1, $cutoff->format('Y-m-d H:i:s'));
        $recent = $this->collection(1, $cutoff->copy()->addSecond()->format('Y-m-d H:i:s'));
        $otherGroup = $this->collection(2, $cutoff->copy()->subHour()->format('Y-m-d H:i:s'));
        DB::table('collections')->where('id', $recent)->update(['added' => now()->subHours(4), 'last_seen_at' => now()->subHours(4)]);

        $this->process(1);

        $this->assertStatus($eligible, CollectionFileCheckStatus::Sized);
        foreach ([$boundary, $recent, $otherGroup] as $id) {
            $this->assertStatus($id, CollectionFileCheckStatus::Default);
        }
        $this->travel(1)->seconds();
        $this->process(1);
        $this->assertStatus($boundary, CollectionFileCheckStatus::Sized);
        $this->assertStatus($recent, CollectionFileCheckStatus::Default);
        $this->assertStatus($otherGroup, CollectionFileCheckStatus::Default);
    }

    public function test_missing_dateadded_falls_back_to_added_and_missing_dates_stay_pending(): void
    {
        $fallback = $this->collection(1, null);
        $unknown = $this->collection(1, null);
        DB::table('collections')->where('id', $fallback)->update(['added' => now()->subHours(3)]);
        DB::table('collections')->where('id', $unknown)->update(['added' => null]);

        $this->process(1);

        $this->assertStatus($fallback, CollectionFileCheckStatus::Sized);
        $this->assertStatus($unknown, CollectionFileCheckStatus::Default);
    }

    public function test_complete_collections_are_ready_immediately(): void
    {
        $storage = $this->storage();
        $headers = [$this->header(1, 1, 'Complete.Release [1/1] '), $this->header(2, 2, 'Complete.Release [1/1] ')];

        $this->assertSame([], $storage->store($headers, ['id' => 1, 'name' => 'alt.test']));

        $this->assertSame(CollectionFileCheckStatus::Sized->value, (int) DB::table('collections')->value('filecheck'));
        $this->assertSame(200, (int) DB::table('collections')->value('filesize'));
    }

    public function test_an_increased_segment_total_reopens_a_sized_collection_even_for_a_duplicate(): void
    {
        $storage = $this->storage();
        $group = ['id' => 1, 'name' => 'alt.test'];
        $name = 'Example [1/1] ';
        $first = $this->header(1, 1, $name, 1);
        $second = $this->header(2, 2, $name);
        $this->assertSame([], $storage->store([$first, $second], $group));
        $id = (int) DB::table('collections')->value('id');
        $this->assertStatus($id, CollectionFileCheckStatus::Sized);
        $this->assertDatabaseHas('binaries', ['totalparts' => 2, 'currentparts' => 2]);

        $this->assertSame([], $storage->store([$this->header(2, 2, $name, 3)], $group));
        $this->assertStatus($id, CollectionFileCheckStatus::Default);
        $this->assertDatabaseHas('binaries', ['totalparts' => 3, 'currentparts' => 2, 'partcheck' => 0]);
    }

    public function test_bounded_pages_preserve_completed_statuses_and_reconcile_all_eligible_collections(): void
    {
        $pending = [];
        foreach (range(1, 5) as $index) {
            $pending[] = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        }
        $inserted = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        DB::table('collections')->where('id', $inserted)->update(['filecheck' => CollectionFileCheckStatus::Inserted->value]);
        $completeParts = $this->collection(1, now()->format('Y-m-d H:i:s'));
        DB::table('collections')->where('id', $completeParts)->update(['filecheck' => CollectionFileCheckStatus::CompleteParts->value]);

        $this->process(null);

        foreach ([...$pending, $completeParts] as $id) {
            $this->assertStatus($id, CollectionFileCheckStatus::Sized);
            $this->assertSame(100, (int) DB::table('collections')->where('id', $id)->value('filesize'));
        }
        $this->assertStatus($inserted, CollectionFileCheckStatus::Inserted);
    }

    public function test_incomplete_nzb_split_set_is_held_past_the_delay(): void
    {
        $id = $this->nzbSplitCollection(declaredFiles: 5, presentFiles: 3, createdAt: now()->subHours(3)->format('Y-m-d H:i:s'));

        $this->process(1);

        $this->assertStatus($id, CollectionFileCheckStatus::Default);
        $this->assertSame(5, (int) DB::table('collections')->where('id', $id)->value('totalfiles'));
    }

    public function test_complete_nzb_split_set_becomes_ready(): void
    {
        $id = $this->nzbSplitCollection(declaredFiles: 5, presentFiles: 5, createdAt: now()->subHours(3)->format('Y-m-d H:i:s'));

        $this->process(1);

        $this->assertStatus($id, CollectionFileCheckStatus::Sized);
    }

    public function test_incomplete_nzb_split_set_is_deleted_at_the_collection_timeout(): void
    {
        $stale = now()->subDays(10)->format('Y-m-d H:i:s');
        $id = $this->nzbSplitCollection(declaredFiles: 5, presentFiles: 3, createdAt: $stale);
        DB::table('collections')->where('id', $id)->update(['last_seen_at' => $stale]);

        $this->process(1);

        $this->assertFalse(DB::table('collections')->where('id', $id)->exists());
    }

    public function test_sparse_collection_waits_for_articles_without_blocking_other_rows_and_expires(): void
    {
        $stale = now()->subHours(3)->format('Y-m-d H:i:s');
        $id = $this->nzbSplitCollection(0, 2, $stale, 'Example');
        DB::table('binaries')->where('collections_id', $id)->update(['totalparts' => 10, 'filenumber' => 0]);
        $next = $this->collection(1, $stale);

        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
        $this->assertSame(0, (int) DB::table('collections')->where('id', $id)->value('totalfiles'));
        $this->assertStatus($next, CollectionFileCheckStatus::Sized);

        $this->travel(3)->days();
        $this->process(1);
        $this->assertDatabaseMissing('collections', ['id' => $id]);
        $this->assertDatabaseMissing('binaries', ['collections_id' => $id]);
        $this->assertStatus($next, CollectionFileCheckStatus::Sized);
    }

    public function test_a_collection_without_binaries_cannot_be_promoted(): void
    {
        $id = DB::table('collections')->insertGetId(['groups_id' => 1, 'dateadded' => now()->subHours(3)]);
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    #[DataProvider('completionCases')]
    public function test_delayed_segment_coverage_uses_the_site_setting(int $threshold, int $received, bool $eligible): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => $threshold]);
        $id = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        $binary = DB::table('binaries')->where('collections_id', $id)->value('id');
        DB::table('binaries')->where('id', $binary)->update(['totalparts' => 100]);
        $parts = [];
        for ($i = 2; $i <= $received; $i++) {
            $parts[] = ['binaries_id' => $binary, 'partnumber' => $i, 'size' => 100, 'number' => $i, 'messageid' => "<$i@example.test>"];
        }
        DB::table('parts')->insert($parts);
        $this->process(1);
        $this->assertStatus($id, $eligible ? CollectionFileCheckStatus::Sized : CollectionFileCheckStatus::PendingCompletion);
    }

    /** @return list<array{int, int, bool}> */
    public static function completionCases(): array
    {
        return [[97, 96, false], [97, 97, true], [90, 96, true], [100, 99, false], [0, 5, true]];
    }

    public function test_late_segments_reopen_a_held_collection(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 95]);
        $group = ['id' => 1, 'name' => 'alt.test'];
        $storage = $this->storage();
        $name = 'Late.Release [1/1] ';
        $this->assertSame([], $storage->store([$this->header(1, 1, $name)], $group));
        DB::table('collections')->update(['dateadded' => now()->subHours(3)]);
        $this->process(1);
        $id = (int) DB::table('collections')->value('id');
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
        $this->assertSame([], $storage->store([$this->header(2, 2, $name)], $group));
        $this->assertStatus($id, CollectionFileCheckStatus::Sized);
    }

    public function test_volume_gaps_block_both_paths_until_the_missing_volume_arrives(): void
    {
        $id = $this->nzbSplitCollection(0, 2, now()->subHours(3)->format('Y-m-d H:i:s'), 'Set');
        foreach ([1 => 1, 2 => 3] as $file => $volume) {
            DB::table('binaries')->where('filenumber', $file)->update([
                'name' => "\"Example.part00$volume.rar\" yEnc", 'filenumber' => 0,
            ]);
        }
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);

        $binary = DB::table('binaries')->insertGetId(['collections_id' => $id, 'totalparts' => 1, 'name' => '"Example.part002.rar" yEnc', 'currentparts' => 1, 'partcheck' => 1]);
        DB::table('parts')->insert(['binaries_id' => $binary, 'partnumber' => 1, 'size' => 100, 'number' => 3, 'messageid' => '<3@example.test>']);
        $handler = new CollectionHandler;
        $this->assertTrue($handler->refreshAggregates([$id]));
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::Sized);
        $this->assertSame(3, (int) DB::table('collections')->where('id', $id)->value('totalfiles'));

        DB::table('binaries')->where('id', $binary)->update(['name' => '"Example.part002.rar.par2" yEnc']);
        $this->assertTrue($handler->refreshAggregates([$id]));
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    public function test_a_segment_outside_the_declared_range_cannot_replace_a_missing_one(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 97]);
        $id = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        DB::table('binaries')->update(['totalparts' => 2]);
        DB::table('parts')->insert(['binaries_id' => DB::table('binaries')->value('id'), 'partnumber' => 3, 'size' => 100, 'number' => 3, 'messageid' => '<3@example.test>']);
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
        $this->assertSame(1, (int) DB::table('binaries')->value('currentparts'));
    }

    public function test_file_zero_does_not_substitute_for_a_missing_numbered_file(): void
    {
        $id = $this->nzbSplitCollection(2, 2, now()->subHours(3)->format('Y-m-d H:i:s'), 'Regular');
        DB::table('binaries')->update(['filenumber' => 0]);
        DB::table('binaries')->where('id', DB::table('binaries')->max('id'))->update(['name' => '[0/2] "Example.nzb.gz" yEnc']);
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    public function test_extra_files_cannot_replace_a_gap_in_the_declared_file_numbers(): void
    {
        $id = $this->nzbSplitCollection(3, 3, now()->subHours(3)->format('Y-m-d H:i:s'), 'Regular');
        DB::table('binaries')->where('filenumber', 2)->update(['filenumber' => 4]);
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    public function test_stale_collection_above_a_younger_reset_collection_is_still_reconciled(): void
    {
        // tmux:start --reset-collections moves dateadded forward on old rows,
        // so a young row can sit below a stale one in id order.
        $reset = $this->collection(1, now()->format('Y-m-d H:i:s'));
        $stale = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        $this->assertGreaterThan($reset, $stale);

        $this->process(1);

        $this->assertStatus($stale, CollectionFileCheckStatus::Sized);
        $this->assertStatus($reset, CollectionFileCheckStatus::Default);
    }

    public function test_stuck_collections_use_last_seen_then_dateadded_then_added(): void
    {
        $old = now()->subDays(10)->format('Y-m-d H:i:s');
        $recent = now()->format('Y-m-d H:i:s');
        $cases = [
            'idle' => [$old, $recent, $recent, false],
            'active' => [$recent, $old, $old, true],
            'unseen_old' => [null, $old, $recent, false],
            'legacy_old' => [null, null, $old, false],
            'legacy_recent' => [null, null, $recent, true],
        ];
        $ids = [];
        foreach ($cases as $name => [$lastSeenAt, $dateadded, $added]) {
            $ids[$name] = $this->collection(1, null);
            DB::table('collections')->where('id', $ids[$name])->update([
                'last_seen_at' => $lastSeenAt, 'dateadded' => $dateadded, 'added' => $added,
            ]);
        }

        (new ReleaseProcessingService(binariesConfig: new BinariesConfig(reconcileBatchSize: 2)))
            ->processIncompleteCollections(1);

        foreach ($cases as $name => [, , , $kept]) {
            $this->assertSame($kept, DB::table('collections')->where('id', $ids[$name])->exists(), $name);
        }
    }

    public function test_missing_whole_files_cannot_be_hidden_by_lowering_the_declared_count(): void
    {
        $id = $this->nzbSplitCollection(
            declaredFiles: 5,
            presentFiles: 3,
            createdAt: now()->subHours(3)->format('Y-m-d H:i:s'),
            subject: '[1/5] "Some.Show.S01E01.1080p.WEB-DL-GRP.part1.rar" yEnc',
        );

        $this->process(1);

        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
        $this->assertSame(5, (int) DB::table('collections')->where('id', $id)->value('totalfiles'));
    }

    public function test_disabling_special_nzb_split_rules_still_requires_all_declared_files(): void
    {
        config(['nntmux.nzbsplit_require_complete_sets' => false]);
        $id = $this->nzbSplitCollection(declaredFiles: 5, presentFiles: 3, createdAt: now()->subHours(3)->format('Y-m-d H:i:s'));

        $this->process(1);

        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    public function test_nzb_split_set_without_declared_file_count_takes_the_stale_path(): void
    {
        $id = $this->nzbSplitCollection(declaredFiles: 0, presentFiles: 3, createdAt: now()->subHours(3)->format('Y-m-d H:i:s'));

        $this->process(1);

        $this->assertStatus($id, CollectionFileCheckStatus::Sized);
    }

    public function test_split_sets_with_unknown_file_counts_are_checked_before_sizing(): void
    {
        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, ['completion_percent' => 50]);
        $id = $this->nzbSplitCollection(0, 1, now()->subHours(3)->format('Y-m-d H:i:s'));
        DB::table('binaries')->update(['totalparts' => 2]);
        $this->process(1);
        $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
    }

    public function test_legacy_incomplete_statuses_are_also_checked_for_missing_files(): void
    {
        $ids = [];
        foreach ([CollectionFileCheckStatus::LegacyIncomplete, CollectionFileCheckStatus::TempComplete, CollectionFileCheckStatus::ZeroPart] as $status) {
            $id = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
            DB::table('collections')->where('id', $id)->update(['filecheck' => $status->value, 'totalfiles' => 5]);
            $ids[] = $id;
        }

        $this->process(1);

        foreach ($ids as $id) {
            $this->assertStatus($id, CollectionFileCheckStatus::PendingCompletion);
            $this->assertSame(5, (int) DB::table('collections')->where('id', $id)->value('totalfiles'));
        }
    }

    public function test_sized_collection_without_bytes_is_deleted_as_unwanted(): void
    {
        $this->createReleaseFormingGroup();

        $empty = $this->collection(1, now()->subHours(3)->format('Y-m-d H:i:s'));
        DB::table('collections')->where('id', $empty)->update(['filecheck' => CollectionFileCheckStatus::Sized->value, 'filesize' => 0]);
        $otherGroup = $this->collection(2, now()->subHours(3)->format('Y-m-d H:i:s'));
        DB::table('collections')->where('id', $otherGroup)->update(['filecheck' => CollectionFileCheckStatus::Sized->value, 'filesize' => 0]);

        (new ReleaseProcessingService(binariesConfig: new BinariesConfig(reconcileBatchSize: 2)))->deleteUnwantedCollections(1);

        $this->assertFalse(DB::table('collections')->where('id', $empty)->exists());
        $this->assertTrue(DB::table('collections')->where('id', $otherGroup)->exists());
    }

    /**
     * @param  list<string>  $binaryNames
     */
    #[DataProvider('par2OnlyCases')]
    public function test_only_collections_made_entirely_of_par2_files_are_deleted(array $binaryNames, bool $deleted): void
    {
        $this->createReleaseFormingGroup();
        $collectionId = $this->sizedCollection(1, $binaryNames);

        (new ReleaseProcessingService(binariesConfig: new BinariesConfig(reconcileBatchSize: 2)))->deleteUnwantedCollections(1);

        $this->assertSame(! $deleted, DB::table('collections')->where('id', $collectionId)->exists());
    }

    /**
     * @return array<string, array{list<string>, bool}>
     */
    public static function par2OnlyCases(): array
    {
        return [
            'index and recovery volumes only' => [['Release.par2', 'Release.vol003+04.par2'], true],
            'upper-case extension' => [['RELEASE.PAR2'], true],
            'par2 inside a quoted subject' => [['"Release.vol00+1.par2" yEnc'], true],
            'par2 next to content' => [['Release.par2', 'Release.part01.rar'], false],
            'content only' => [['Release.part01.rar'], false],
            'par2 without the leading dot' => [['Release-par2.rar'], false],
            'no binaries at all' => [[], false],
        ];
    }

    public function test_par2_only_cleanup_for_one_group_leaves_other_groups_alone(): void
    {
        $this->createReleaseFormingGroup();
        $ownGroup = $this->sizedCollection(1, ['Release.par2']);
        $otherGroup = $this->sizedCollection(2, ['Release.par2']);

        (new ReleaseProcessingService(binariesConfig: new BinariesConfig(reconcileBatchSize: 2)))->deleteUnwantedCollections(1);

        $this->assertFalse(DB::table('collections')->where('id', $ownGroup)->exists());
        $this->assertTrue(DB::table('collections')->where('id', $otherGroup)->exists());
    }

    private function createReleaseFormingGroup(): void
    {
        if (! Schema::hasTable('usenet_groups')) {
            Schema::create('usenet_groups', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->bigInteger('minsizetoformrelease')->nullable();
                $table->integer('minfilestoformrelease')->nullable();
            });
        }
        DB::table('usenet_groups')->insertOrIgnore(['id' => 1, 'name' => 'alt.test']);
    }

    /**
     * A sized collection with bytes, holding one binary per given name.
     *
     * @param  list<string>  $binaryNames
     */
    private function sizedCollection(int $groupId, array $binaryNames): int
    {
        $id = DB::table('collections')->insertGetId([
            'groups_id' => $groupId,
            'dateadded' => now(),
            'added' => now(),
            'last_seen_at' => now(),
            'totalfiles' => max(1, \count($binaryNames)),
            'filecheck' => CollectionFileCheckStatus::Sized->value,
            'filesize' => 1_000_000_000,
        ]);
        foreach ($binaryNames as $name) {
            DB::table('binaries')->insert(['collections_id' => $id, 'name' => $name, 'totalparts' => 1]);
        }

        return $id;
    }

    private function process(?int $groupId): void
    {
        $processor = new ReleaseProcessingService(binariesConfig: new BinariesConfig(reconcileBatchSize: 2));
        $processor->processIncompleteCollections($groupId);
        $processor->processCollectionSizes($groupId);
    }

    private function assertStatus(int $collectionId, CollectionFileCheckStatus $status): void
    {
        $this->assertSame($status->value, (int) DB::table('collections')->where('id', $collectionId)->value('filecheck'));
    }

    private function collection(int $groupId, ?string $createdAt): int
    {
        $id = DB::table('collections')->insertGetId([
            'groups_id' => $groupId,
            'dateadded' => $createdAt,
            'added' => $createdAt,
            'last_seen_at' => now(),
            'totalfiles' => 1,
        ]);
        $binaryId = DB::table('binaries')->insertGetId(['collections_id' => $id, 'totalparts' => 1]);
        DB::table('parts')->insert([
            'binaries_id' => $binaryId, 'partnumber' => 1, 'size' => 100,
            'number' => $binaryId, 'messageid' => '<'.$binaryId.'@example.test>',
        ]);

        return $id;
    }

    /**
     * A collection whose binaries are all fully posted; only whole files are missing.
     */
    private function nzbSplitCollection(
        int $declaredFiles,
        int $presentFiles,
        string $createdAt,
        string $subject = '[1/5] "MLB__NZBSPLIT__d5e69bbf16e52f8bc43063b814526b7f__NZBSPLIT__MLB_RS_2026_Detroit_Tigers_vs_Chicago_White_Sox_20_09_720pEN60fps_DSN.7z.001" yEnc',
    ): int {
        $id = DB::table('collections')->insertGetId([
            'subject' => $subject,
            'groups_id' => 1,
            'dateadded' => $createdAt,
            'added' => $createdAt,
            'last_seen_at' => now(),
            'totalfiles' => $declaredFiles,
        ]);

        foreach (range(1, $presentFiles) as $file) {
            $binaryId = DB::table('binaries')->insertGetId(['collections_id' => $id, 'totalparts' => 1, 'filenumber' => $file]);
            DB::table('parts')->insert([
                'binaries_id' => $binaryId, 'partnumber' => 1, 'size' => 100,
                'number' => $binaryId, 'messageid' => '<split-'.$binaryId.'@example.test>',
            ]);
        }

        return $id;
    }

    private function storage(): HeaderStorageService
    {
        return new HeaderStorageService(new CollectionHandler(new class extends CollectionsCleaningService
        {
            public function collectionsCleaner(string $subject, string $groupName = ''): array
            {
                return ['id' => 0, 'name' => $subject];
            }
        }), config: new BinariesConfig(headerChunkSize: 2, sqlChunkSize: 2));
    }

    /** @return array<string, mixed> */
    private function header(int $number, int $part, string $subject = 'Unknown.Count.Release', int $total = 2): array
    {
        return [
            'Number' => $number, 'From' => 'poster@example.test', 'Date' => now()->timestamp,
            'Message-ID' => '<'.$number.'@example.test>', 'Bytes' => 100, 'Xref' => '',
            'matches' => [$subject.' ('.$part.'/'.$total.')', $subject, $part, $total],
        ];
    }

    private function createTables(): void
    {
        $this->ownsTables = true;
        Schema::create('collections', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('subject')->default('');
            $table->string('fromname')->default('');
            $table->dateTime('date')->nullable();
            $table->string('xref')->default('');
            $table->unsignedInteger('groups_id');
            $table->unsignedInteger('totalfiles')->default(0);
            $table->binary('collectionhash', 20, true)->nullable()->unique();
            $table->integer('collection_regexes_id')->default(0);
            $table->dateTime('dateadded')->nullable();
            $table->dateTime('added')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->integer('filecheck')->default(0);
            $table->unsignedBigInteger('filesize')->default(0);
            $table->string('noise')->default('');
        });
        Schema::create('collection_groups', function (Blueprint $table): void {
            $table->unsignedInteger('collections_id');
            $table->string('group_name');
            $table->unique(['collections_id', 'group_name']);
        });
        Schema::create('binaries', function (Blueprint $table): void {
            $table->increments('id');
            $table->binary('binaryhash', 16, true)->nullable();
            $table->string('name')->default('');
            $table->unsignedInteger('collections_id');
            $table->integer('totalparts')->default(0);
            $table->integer('currentparts')->default(0);
            $table->integer('filenumber')->default(0);
            $table->unsignedBigInteger('partsize')->default(0);
            $table->integer('partcheck')->default(0);
            $table->unique(['collections_id', 'binaryhash']);
        });
        Schema::create('parts', function (Blueprint $table): void {
            $table->unsignedInteger('binaries_id');
            $table->unsignedBigInteger('number');
            $table->string('messageid');
            $table->unsignedInteger('partnumber');
            $table->unsignedInteger('size');
            $table->primary(['binaries_id', 'partnumber']);
        });
    }
}
