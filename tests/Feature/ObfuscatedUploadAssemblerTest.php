<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\CollectionFileCheckStatus;
use App\Enums\ConfigurationDomain;
use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\CollectionHandler;
use App\Services\Binaries\HeaderStorageService;
use App\Services\Binaries\Obfuscated\ObfuscatedUploadAssembler;
use App\Services\Binaries\Obfuscated\ObfuscatedUploadConfig;
use App\Services\Binaries\Obfuscated\RandomPosterVerifier;
use App\Services\CollectionsCleaningService;
use App\Services\NNTP\NNTPService;
use App\Services\ReleaseProcessingService;
use App\Services\Releases\ReleaseManagementService;
use App\Services\Yenc\YencPart;
use App\Support\CollectionSubject;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ConfigurationTestBuilder;
use Tests\TestCase;

final class ObfuscatedUploadAssemblerTest extends TestCase
{
    private const int GROUP = 1;

    private int $articleNumber = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'nntmux.echocli' => false]);
        DB::purge();
        DB::reconnect();
        $this->travelTo(now()->startOfSecond());
        $this->createTables();
    }

    protected function tearDown(): void
    {
        foreach (['parts', 'binaries', 'collection_groups', 'collections'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_random_posters_require_every_yenc_range_and_dry_run_does_not_write(): void
    {
        $this->randomPosters();
        $config = new ObfuscatedUploadConfig(enabled: true, verifyArticles: 2);
        $nntp = $this->createMock(NNTPService::class);
        $nntp->expects($this->exactly(2))->method('doConnect')->willReturn(true);
        $nntp->expects($this->exactly(4))->method('getArticleByMessageID')->willReturnCallback(
            static fn (string $id) => ['data' => 'abc', 'part' => $id === '<1000@nyuu>'
                ? new YencPart('Movie.mkv', 6, 1, 1, 3) : new YencPart('Movie.mkv', 6, 2, 4, 6)]
        );
        $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
        $this->assertCount(1, $assembler->assembleGroup(self::GROUP, true)->planned);
        $this->assertSame(2, DB::table('collections')->count());
        $this->assertSame(1, $assembler->assembleGroup(self::GROUP)->merged);
        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(2, (int) DB::table('binaries')->value('currentparts'));
        $this->assertSame(2, DB::table('parts')->count());
    }

    public function test_isolated_counter_media_survives_both_minimum_file_checks_only_after_verification(): void
    {
        $this->store([
            $this->header('Alice', '[1/2] "abcdefgh.bin" yEnc', 1, 2),
            $this->header('Bob', '[2/2] "ijklmnop.bin" yEnc', 2, 2),
        ]);
        DB::table('collections')->update(['collection_regexes_id' => CollectionSubject::ISOLATED]);
        $this->travel(30)->minutes();
        $config = new ObfuscatedUploadConfig(enabled: true, verifyArticles: 2);
        $nntp = $this->createMock(NNTPService::class);
        $nntp->method('doConnect')->willReturn(true);
        $nntp->expects($this->exactly(2))->method('getArticleByMessageID')->willReturn(
            ['data' => 'abc', 'part' => new YencPart('Movie.mp4', 6, 1, 1, 3)],
            ['data' => 'def', 'part' => new YencPart('Movie.mp4', 6, 2, 4, 6)]
        );
        $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
        $this->assertSame(1, $assembler->assembleGroup(self::GROUP)->merged);
        $verified = DB::table('collections')->sole();
        $this->assertSame(ObfuscatedUploadAssembler::VERIFIED_MEDIA, $verified->collection_regexes_id);
        $this->assertSame(1, $verified->totalfiles);

        ConfigurationTestBuilder::update(ConfigurationDomain::Ingestion, [
            'min_files_to_form_release' => 2, 'min_size_to_form_release' => 100,
        ]);
        DB::statement('CREATE TABLE usenet_groups (id INT, name TEXT, minfilestoformrelease INT, minsizetoformrelease INT)');
        DB::statement("INSERT INTO usenet_groups VALUES (1, 'alt.test', 2, 0)");
        DB::statement('CREATE TABLE releases (id INT, groups_id INT, guid TEXT, size INT, totalpart INT)');
        DB::statement('CREATE TABLE release_regexes (releases_id INT, collection_regex_id INT)');
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', static fn ($a, $b) => max((int) $a, (int) $b), 2);
        foreach ([1 => ObfuscatedUploadAssembler::VERIFIED_MEDIA, 2 => ObfuscatedUploadAssembler::ASSEMBLED_REGEX_ID] as $id => $rule) {
            DB::table('releases')->insert(['id' => $id, 'groups_id' => 1, 'guid' => "test$id", 'size' => 200, 'totalpart' => 1]);
            DB::table('release_regexes')->insert(['releases_id' => $id, 'collection_regex_id' => $rule]);
            DB::table('collections')->insert(['groups_id' => 1, 'collection_regexes_id' => $rule, 'totalfiles' => 1,
                'filesize' => $id === 1 ? 50 : 200, 'filecheck' => CollectionFileCheckStatus::Sized->value]);
        }
        $management = $this->createMock(ReleaseManagementService::class);
        $management->expects($this->once())->method('deleteSingle')->with(['g' => 'test2', 'i' => 2], $this->anything(), $this->anything());
        $processor = new ReleaseProcessingService(releaseManagement: $management);
        $processor->deleteUnwantedCollections(1);
        $this->assertSame($verified->id, DB::table('collections')->sole()->id);
        $processor->deletedReleasesByGroup(1);
    }

    public function test_disputed_volumes_require_matching_yenc_names_and_share_a_group_budget(): void
    {
        $this->ingestUncountedFile('same', 4);
        $this->ingestUncountedFile('same', 2);
        $this->ingestUncountedFile('same', 2);
        $this->randomPosters();
        $config = new ObfuscatedUploadConfig(enabled: true, minArticles: 2, ambiguousPolicy: 'skip', verifyArticles: 5);
        foreach (['Unrelated', 'Set'] as $stem) {
            $nntp = $this->createMock(NNTPService::class);
            $nntp->method('doConnect')->willReturn(true);
            $nntp->expects($this->exactly(5))->method('getArticleByMessageID')->willReturn(
                ['data' => 'abc', 'part' => new YencPart('Set.mkv', 12, 1, 1, 3)],
                ['data' => 'abc', 'part' => new YencPart('Set.vol01+02.par2', 6, 1, 1, 3)],
                ['data' => 'def', 'part' => new YencPart('Set.vol01+02.par2', 6, 2, 4, 6)],
                ['data' => 'abc', 'part' => new YencPart($stem.'.vol03+02.par2', 6, 1, 1, 3)],
                ['data' => 'def', 'part' => new YencPart($stem.'.vol03+02.par2', 6, 2, 4, 6)]
            );
            $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
            $result = $assembler->assembleGroup(self::GROUP);
            $this->assertSame($stem === 'Set' ? 1 : 0, $result->merged);
        }
        $this->assertSame(3, DB::table('collections')->count());
        $this->assertSame(10, DB::table('parts')->count());
    }

    public function test_disputed_segments_cannot_swap_slots_during_verification(): void
    {
        $this->ingestUncountedFile('poster', 3);
        $this->ingestUncountedFile('poster', 2);
        $this->ingestUncountedFile('poster', 2);
        $this->travel(30)->minutes();
        $config = new ObfuscatedUploadConfig(enabled: true, minArticles: 2, ambiguousPolicy: 'skip', verifyArticles: 5);
        $nntp = $this->createMock(NNTPService::class);
        $nntp->method('doConnect')->willReturn(true);
        $nntp->expects($this->exactly(5))->method('getArticleByMessageID')->willReturnCallback(static function (string $id): array {
            if ($id === '<1000@nyuu>') {
                DB::table('parts')->whereIn('number', [1003, 1004])->update(['partnumber' => DB::raw('3 - partnumber')]);

                return ['data' => 'abc', 'part' => new YencPart('Set.mkv', 9, 1, 1, 3)];
            }
            $number = (int) substr($id, 1);
            $part = $number % 2 === 1 ? 1 : 2;
            $name = $number < 1005 ? 'Set.vol01+02.par2' : 'Set.vol03+02.par2';

            return ['data' => 'abc', 'part' => new YencPart($name, 6, $part, $part * 3 - 2, $part * 3)];
        });
        $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
        $this->assertSame(1, $assembler->assembleGroup(self::GROUP)->failed);
        $this->assertSame(7, DB::table('collections')->count());
    }

    public function test_hold_does_not_capture_a_separate_file_from_the_same_poster(): void
    {
        $this->ingestCountedUpload('shared', [3, 2]);
        $this->store([$this->header('shared', '[1/1] "Separate.mp4" yEnc', 1, 1)]);
        $this->assertSame(5, $this->assembler()->assembleGroup(self::GROUP)->held);
        $this->assertSame(CollectionFileCheckStatus::Sized->value, DB::table('collections')->where('totalfiles', 1)->value('filecheck'));
    }

    public function test_pack_needs_all_file_slots_one_poster_and_distinct_articles_before_reassembly(): void
    {
        $this->store([
            $this->header('one', '[1/3] "First.mp4" yEnc', 1, 2),
            $this->header('one', '[1/3] "First.mp4" yEnc', 2, 2),
            $this->header('one', '[3/3] "Third.mp4" yEnc', 1, 1),
        ]);
        DB::table('collections')->update(['collection_regexes_id' => CollectionSubject::MEDIA]);
        $this->travel(30)->minutes();
        $this->assertSame([], $this->assembler()->assembleGroup(self::GROUP)->planned);
        $this->store([$this->header('two', '[2/3] "Second.mp4" yEnc', 1, 1)]);
        DB::table('collections')->update(['collection_regexes_id' => CollectionSubject::MEDIA]);
        $this->assertSame([], $this->assembler()->assembleGroup(self::GROUP)->planned);
        DB::table('collections')->update(['fromname' => 'one']);
        $this->assertSame([], $this->assembler()->assembleGroup(self::GROUP)->planned);
        $this->travel(30)->minutes();
        DB::table('parts')->where('number', 1003)->update(['number' => 1001]);
        $this->assertSame([], $this->assembler()->assembleGroup(self::GROUP)->planned);
        DB::table('parts')->where('messageid', '<1003@nyuu>')->update(['number' => 1003]);
        $this->assertCount(1, $this->assembler()->assembleGroup(self::GROUP, true)->planned);
        $this->assertSame(3, DB::table('collections')->count());
        $this->assertSame(1, $this->assembler()->assembleGroup(self::GROUP)->merged);
        $pack = DB::table('collections')->sole();
        $this->assertSame(ObfuscatedUploadAssembler::NUMBERED_PACK, $pack->collection_regexes_id);
        $this->assertSame(CollectionFileCheckStatus::Sized->value, $pack->filecheck);
        $this->assertSame(400, $pack->filesize);
        $this->assertSame(4, DB::table('parts')->count());
        $this->assertSame([1, 2, 3], DB::table('binaries')->orderBy('filenumber')->pluck('filenumber')->all());
        $this->assertSame([], $this->assembler()->assembleGroup(self::GROUP)->planned);
    }

    public function test_message_replaced_during_verification_cancels_the_merge(): void
    {
        $this->randomPosters();
        $config = new ObfuscatedUploadConfig(enabled: true, verifyArticles: 2);
        $nntp = $this->createMock(NNTPService::class);
        $nntp->method('doConnect')->willReturn(true);
        $nntp->method('getArticleByMessageID')->willReturnCallback(static function (string $id): array {
            if ($id === '<1000@nyuu>') {
                return ['data' => 'abc', 'part' => new YencPart('Movie.mkv', 6, 1, 1, 3)];
            }
            DB::table('parts')->where('number', 1000)->update(['messageid' => '<replacement@nyuu>']);

            return ['data' => 'def', 'part' => new YencPart('Movie.mkv', 6, 2, 4, 6)];
        });
        $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
        $this->assertSame(1, $assembler->assembleGroup(self::GROUP)->failed);
        $this->assertSame(2, DB::table('collections')->count());
        $this->assertSame(2, DB::table('binaries')->count());
    }

    public function test_missing_or_contradictory_yenc_evidence_never_merges_random_posters(): void
    {
        $this->randomPosters();
        foreach ([null, new YencPart('Other.mkv', 6, 2, 4, 6), new YencPart('Movie.mkv', 6, 2, 3, 5),
            new YencPart('Movie.mkv', 7, 2, 4, 6), new YencPart('Movie.mkv', 6, 1, 4, 6)] as $bad) {
            $nntp = $this->createMock(NNTPService::class);
            $nntp->method('doConnect')->willReturn(true);
            $nntp->expects($this->exactly(2))->method('getArticleByMessageID')->willReturn(
                ['data' => 'abc', 'part' => new YencPart('Movie.mkv', 6, 1, 1, 3)], ['data' => 'def', 'part' => $bad]
            );
            $config = new ObfuscatedUploadConfig(enabled: true, verifyArticles: 2);
            $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
            $this->assertSame([], $assembler->assembleGroup(self::GROUP)->planned);
        }
        $this->assertSame(2, DB::table('collections')->count());
    }

    public function test_no_network_without_budget_or_for_overlapping_article_numbers(): void
    {
        $this->randomPosters();
        $nntp = $this->createMock(NNTPService::class);
        $nntp->expects($this->never())->method('doConnect');
        foreach ([0, 1, 2] as $budget) {
            if ($budget === 2) {
                DB::table('parts')->update(['number' => 1000]);
            }
            $config = new ObfuscatedUploadConfig(enabled: true, verifyArticles: $budget);
            $assembler = new ObfuscatedUploadAssembler($config, verifier: new RandomPosterVerifier($config, $nntp));
            $this->assertSame([], $assembler->assembleGroup(self::GROUP)->planned);
        }
    }

    private function randomPosters(): void
    {
        $this->store([
            $this->header('Alice', str_repeat('a', 64).' yEnc', 1, 2),
            $this->header('Bob', str_repeat('b', 64).' yEnc', 2, 2),
        ]);
        DB::table('collections')->whereIn('fromname', ['Alice', 'Bob'])->update(['collection_regexes_id' => CollectionSubject::OPAQUE]);
        $this->travel(30)->minutes();
    }

    public function test_randomized_articles_are_merged_into_one_sized_collection(): void
    {
        $this->ingestCountedUpload('bob@home.com', [3, 2]);
        $source = (int) DB::table('collections')->max('id');
        DB::table('collection_groups')->insert(['collections_id' => $source, 'group_name' => 'alt.binaries.crosspost']);
        $this->travel(30)->minutes();

        $result = $this->assembler()->assembleGroup(self::GROUP);

        $this->assertSame(1, $result->merged);
        $this->assertSame(5, $result->mergedArticles);
        $collection = DB::table('collections')->sole();
        $this->assertSame(CollectionFileCheckStatus::Sized->value, (int) $collection->filecheck);
        $this->assertSame(2, (int) $collection->totalfiles);
        $this->assertSame(500, (int) $collection->filesize);
        $this->assertSame(ObfuscatedUploadAssembler::ASSEMBLED_REGEX_ID, (int) $collection->collection_regexes_id);
        $this->assertMatchesRegularExpression('/^Rnd[A-Za-z0-9]+$/', $collection->subject, 'bare name, no counter or quotes');
        $this->assertSame([3, 2], DB::table('binaries')->orderBy('filenumber')->pluck('totalparts')->map('intval')->all());
        $this->assertSame([3, 2], DB::table('binaries')->orderBy('filenumber')->pluck('currentparts')->map('intval')->all());
        $this->assertSame(5, DB::table('parts')->whereIn('binaries_id', DB::table('binaries')->pluck('id'))->count());
        $this->assertSame(['alt.binaries.crosspost', 'alt.binaries.test'], DB::table('collection_groups')->where('collections_id', $collection->id)->orderBy('group_name')->pluck('group_name')->all());
        $this->assertSame(0, DB::table('collection_groups')->where('collections_id', '<>', $collection->id)->count());
    }

    public function test_dry_run_and_repeated_runs_leave_the_tables_alone(): void
    {
        $this->ingestCountedUpload('bob@home.com', [3, 2]);
        $this->travel(30)->minutes();

        $dryRun = $this->assembler()->assembleGroup(self::GROUP, dryRun: true);

        $this->assertCount(1, $dryRun->planned);
        $this->assertSame(0, $dryRun->merged);
        $this->assertSame(5, DB::table('collections')->count());

        $this->assembler()->assembleGroup(self::GROUP);
        $snapshot = DB::table('collections')->get()->toArray();
        $again = $this->assembler()->assembleGroup(self::GROUP);

        $this->assertSame(0, $again->merged);
        $this->assertEquals($snapshot, DB::table('collections')->get()->toArray());
    }

    public function test_same_size_volumes_without_a_file_counter_are_assigned_by_posting_order(): void
    {
        // a.b.misc style: `[k/N]` is read as file and part counter, two PAR2 volumes share a size.
        $poster = '3c1a7b61e895@4ccd9408f595.invalid';
        $this->ingestUncountedFile($poster, 4);
        $volumeA = $this->ingestUncountedFile($poster, 2);
        $volumeB = $this->ingestUncountedFile($poster, 2);
        $this->travel(30)->minutes();

        $result = $this->assembler()->assembleGroup(self::GROUP);

        $this->assertSame(1, $result->merged);
        $this->assertSame(2, $result->planned[0]->ambiguousFiles());
        $this->assertSame([4, 2, 2], DB::table('binaries')->orderBy('filenumber')->pluck('totalparts')->map('intval')->all());
        $volumes = DB::table('binaries')->where('totalparts', 2)->orderBy('filenumber')->pluck('id');
        $this->assertSame($volumeA, DB::table('parts')->where('binaries_id', $volumes[0])->orderBy('partnumber')->pluck('number')->map('intval')->all());
        $this->assertSame($volumeB, DB::table('parts')->where('binaries_id', $volumes[1])->orderBy('partnumber')->pluck('number')->map('intval')->all());
    }

    public function test_incomplete_upload_is_held_past_the_collection_delay_and_released_after_the_hold(): void
    {
        $this->ingestCountedUpload('bob@home.com', [3, 2], skipPart: [1, 2]);
        $this->travel(3)->hours();

        $this->processor()->processIncompleteCollections(self::GROUP);

        $this->assertSame([CollectionFileCheckStatus::ObfuscatedHold->value], $this->statuses());
        $this->assertSame(4, DB::table('collections')->count());

        $this->travel(7)->hours();
        $this->processor()->processIncompleteCollections(self::GROUP);

        $this->assertNotContains(CollectionFileCheckStatus::ObfuscatedHold->value, $this->statuses());
    }

    public function test_disabled_assembler_leaves_incomplete_articles_waiting_for_segments(): void
    {
        $this->ingestCountedUpload('bob@home.com', [3, 2]);
        $this->travel(3)->hours();

        $this->processor(enabled: false)->processIncompleteCollections(self::GROUP);

        $this->assertSame(5, DB::table('collections')->count());
        $this->assertSame([CollectionFileCheckStatus::PendingCompletion->value], $this->statuses());
    }

    public function test_command_dry_run_reports_without_writing(): void
    {
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->boolean('active')->default(true);
        });
        DB::table('usenet_groups')->insert(['id' => self::GROUP, 'name' => 'alt.binaries.test', 'active' => 1]);
        config(['nntmux.cbp.obfuscated.min_articles' => 2]);
        $this->ingestCountedUpload('bob@home.com', [3, 2]);
        $this->travel(30)->minutes();

        $this->artisan('cbp:assemble-obfuscated', ['--group' => ['alt.binaries.test'], '--dry-run' => true])
            ->expectsOutputToContain('Dry run: would assemble 1 upload(s)')
            ->assertSuccessful();

        $this->assertSame(5, DB::table('collections')->count());
        Schema::drop('usenet_groups');
    }

    /**
     * @param  list<int>  $partsPerFile
     * @param  array{0: int, 1: int}|null  $skipPart  [file, part] left out
     */
    private function ingestCountedUpload(string $poster, array $partsPerFile, ?array $skipPart = null): void
    {
        $headers = [];
        $totalFiles = \count($partsPerFile);
        foreach ($partsPerFile as $index => $totalParts) {
            foreach (range(1, $totalParts) as $part) {
                if ($skipPart === [$index + 1, $part]) {
                    continue;
                }
                $subject = sprintf('[%d/%d] "Rnd%s" yEnc', $index + 1, $totalFiles, $this->randomToken());
                $headers[] = $this->header($poster, $subject, $part, $totalParts);
            }
        }
        $this->store($headers);
    }

    /**
     * @return list<int> article numbers in part order
     */
    private function ingestUncountedFile(string $poster, int $totalParts): array
    {
        $headers = [];
        foreach (range(1, $totalParts) as $part) {
            $subject = sprintf('[%d/%d] "%s.bin" yEnc', $part, $totalParts, bin2hex(random_bytes(8)));
            $headers[] = $this->header($poster, $subject, $part, $totalParts);
        }
        $this->store($headers);

        return array_map(static fn (array $header): int => $header['Number'], $headers);
    }

    /**
     * @return array<string, mixed>
     */
    private function header(string $poster, string $subject, int $part, int $totalParts): array
    {
        $number = $this->articleNumber++;

        return [
            'Number' => $number, 'From' => $poster, 'Date' => now()->timestamp,
            'Message-ID' => '<'.$number.'@nyuu>', 'Bytes' => 100, 'Xref' => '',
            'matches' => [$subject.' ('.$part.'/'.$totalParts.')', $subject, $part, $totalParts],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $headers
     */
    private function store(array $headers): void
    {
        $storage = new HeaderStorageService(new CollectionHandler(new class extends CollectionsCleaningService
        {
            public function collectionsCleaner(string $subject, string $groupName = ''): array
            {
                return ['id' => -10, 'name' => $subject];
            }
        }), config: new BinariesConfig(headerChunkSize: 50, sqlChunkSize: 50));

        $this->assertSame([], $storage->store($headers, ['id' => self::GROUP, 'name' => 'alt.binaries.test']));
    }

    private function randomToken(): string
    {
        $token = '';
        foreach (range(1, 24) as $index) {
            $token .= ['a', 'B', '7'][$index % 3].chr(random_int(0, 1) === 1 ? random_int(65, 90) : random_int(97, 122));
        }

        return $token;
    }

    private function config(bool $enabled = true): ObfuscatedUploadConfig
    {
        return new ObfuscatedUploadConfig(enabled: $enabled, minArticles: 2);
    }

    private function assembler(): ObfuscatedUploadAssembler
    {
        return new ObfuscatedUploadAssembler($this->config());
    }

    private function processor(bool $enabled = true): ReleaseProcessingService
    {
        return new ReleaseProcessingService(
            binariesConfig: new BinariesConfig(reconcileBatchSize: 50),
            obfuscatedUploadAssembler: new ObfuscatedUploadAssembler($this->config($enabled)),
        );
    }

    /**
     * @return list<int>
     */
    private function statuses(): array
    {
        return DB::table('collections')->distinct()->pluck('filecheck')->map('intval')->values()->all();
    }

    private function createTables(): void
    {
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
            $table->integer('releases_id')->nullable();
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
