<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Binaries\BinariesConfig;
use App\Services\Binaries\CompanionImageMatcher;
use App\Services\Binaries\HeaderStorageService;
use App\Services\CollectionsCleaningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An image posted as one file of an upload, under a name of its own, is stored with that upload.
 */
final class CompanionImageGroupingTest extends TestCase
{
    private const string GROUP = 'alt.binaries.erotica.erotica';

    private const int POSTED_AT = 1_790_000_000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge();
        DB::reconnect();
        // SQLite evaluates `X REGEXP Y` as regexp(Y, X).
        DB::connection()->getPdo()->createFunction(
            'REGEXP',
            static fn (?string $pattern, ?string $subject): int => $subject !== null && $pattern !== null
                && @preg_match('/'.str_replace('/', '\/', $pattern).'/i', $subject) === 1 ? 1 : 0,
            2
        );
        Cache::flush();
        DB::statement('CREATE TABLE collection_regexes (
            id INTEGER PRIMARY KEY, group_regex VARCHAR(255), regex VARCHAR(255),
            status INT DEFAULT 1, ordinal INT DEFAULT 0
        )');
        DB::statement('CREATE TABLE collections (
            id INTEGER PRIMARY KEY, subject VARCHAR(255), fromname VARCHAR(255), date DATETIME NULL,
            xref TEXT DEFAULT \'\', groups_id INT, totalfiles INT, collectionhash VARCHAR(40) UNIQUE,
            collection_regexes_id INT, dateadded DATETIME NULL, last_seen_at DATETIME NULL,
            filecheck INT DEFAULT 0, filesize INT DEFAULT 0, noise VARCHAR(64) DEFAULT \'\'
        )');
        DB::statement('CREATE TABLE collection_groups (collections_id INT, group_name VARCHAR(255), UNIQUE(collections_id, group_name))');
        DB::statement('CREATE TABLE binaries (
            id INTEGER PRIMARY KEY, binaryhash BLOB, name VARCHAR(255), collections_id INT, totalparts INT,
            currentparts INT, filenumber INT, partsize INT, partcheck INT DEFAULT 0, UNIQUE(binaryhash, collections_id)
        )');
        DB::statement('CREATE TABLE parts (
            binaries_id INT, number INT, messageid VARCHAR(255), partnumber INT, size INT, UNIQUE(binaries_id, partnumber)
        )');
    }

    public function test_a_separately_named_image_is_stored_with_the_upload_it_was_posted_with(): void
    {
        $failed = $this->store([
            self::header(100, '[2/3] - "00-thumbnail.jpg" yEnc', poster: 'poster-b'),
            self::header(101, '[1/3] - "Some.Release.1080p.mp4.par2" yEnc', poster: 'poster-a'),
            self::header(102, '[3/3] - "Some.Release.1080p.mp4" yEnc', part: 1, parts: 2, poster: 'poster-c'),
            self::header(103, '[3/3] - "Some.Release.1080p.mp4" yEnc', part: 2, parts: 2, poster: 'poster-c'),
        ]);

        $this->assertSame([], $failed);
        $this->assertSame(
            ['[3/3] - "Some.Release.1080p.mp4" yEnc'],
            DB::table('collections')->pluck('subject')->all(),
            'One collection, named after the upload even though the image was scanned first.',
        );
        $this->assertSame(
            [1 => '[1/3] - "Some.Release.1080p.mp4.par2" yEnc', 2 => '[2/3] - "00-thumbnail.jpg" yEnc', 3 => '[3/3] - "Some.Release.1080p.mp4" yEnc'],
            DB::table('binaries')->orderBy('filenumber')->pluck('name', 'filenumber')->all(),
        );
        $this->assertSame(4, DB::table('parts')->count());
    }

    public function test_an_image_and_its_upload_are_joined_across_storage_chunks(): void
    {
        $this->store([
            self::header(100, '[1/2] - "Some.Release.1080p.mp4" yEnc', part: 1, parts: 2),
            self::header(101, '[1/2] - "Some.Release.1080p.mp4" yEnc', part: 2, parts: 2),
            self::header(102, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ], new BinariesConfig(headerChunkSize: 2, sqlChunkSize: 50));

        $this->assertSame(1, DB::table('collections')->count());
        $this->assertSame(2, DB::table('binaries')->count());
    }

    public function test_uploads_posted_back_to_back_each_keep_their_own_image(): void
    {
        $this->store([
            self::header(100, '[1/2] - "First.Release.mp4" yEnc'),
            self::header(101, '[2/2] - "00-thumbnail.jpg" yEnc', bytes: 111),
            self::header(102, '[1/2] - "Second.Release.mp4" yEnc'),
            self::header(103, '[2/2] - "00-thumbnail.jpg" yEnc', bytes: 222),
        ]);

        $this->assertSame(
            ['[1/2] - "First.Release.mp4" yEnc' => 111, '[1/2] - "Second.Release.mp4" yEnc' => 222],
            DB::table('binaries as b')
                ->join('collections as c', 'c.id', '=', 'b.collections_id')
                ->where('b.filenumber', 2)
                ->orderBy('c.subject')
                ->pluck('b.partsize', 'c.subject')
                ->map(static fn (mixed $size): int => (int) $size)
                ->all(),
        );
        $this->assertSame(2, DB::table('collections')->count());
    }

    public function test_an_image_named_after_its_release_stays_with_it_when_another_upload_is_nearer(): void
    {
        $this->store([
            self::header(100, '[1/2] - "First.Release.mkv" yEnc'),
            self::header(140, '[2/2] - "First.Release.jpg" yEnc'),
            self::header(141, '[1/2] - "Second.Release.mkv" yEnc'),
        ]);

        $this->assertSame(
            ['[1/2] - "First.Release.mkv" yEnc' => 2, '[1/2] - "Second.Release.mkv" yEnc' => 1],
            DB::table('collections as c')
                ->join('binaries as b', 'b.collections_id', '=', 'c.id')
                ->groupBy('c.subject')
                ->orderBy('c.subject')
                ->selectRaw('c.subject, COUNT(*) AS files')
                ->pluck('files', 'subject')
                ->map(static fn (mixed $files): int => (int) $files)
                ->all(),
        );
    }

    /**
     * @return iterable<string, array{0: list<array<string, mixed>>}>
     */
    public static function imagesWithoutAnUpload(): iterable
    {
        yield 'a picture set has no other kind of file' => [[
            self::header(100, '[1/3] - "holiday-001.jpg" yEnc'),
            self::header(101, '[2/3] - "holiday-002.jpg" yEnc'),
            self::header(102, '[3/3] - "holiday-003.jpg" yEnc'),
        ]];
        yield 'the nearest file is far away in the group' => [[
            self::header(100, '[1/2] - "Some.Release.mp4" yEnc'),
            self::header(400, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ]];
        yield 'the nearest file was posted much earlier' => [[
            self::header(100, '[1/2] - "Some.Release.mp4" yEnc', postedAt: self::POSTED_AT - 3600),
            self::header(101, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ]];
        yield 'the neighbour has another file total' => [[
            self::header(100, '[1/5] - "Some.Release.mp4" yEnc'),
            self::header(101, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ]];
        yield 'the neighbour already is that file of its upload' => [[
            self::header(100, '[2/2] - "Some.Release.mp4" yEnc'),
            self::header(101, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ]];
        yield 'the image has no file counter' => [[
            self::header(100, '[1/2] - "Some.Release.mp4" yEnc'),
            self::header(101, '"00-thumbnail.jpg" yEnc'),
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $headers
     */
    #[DataProvider('imagesWithoutAnUpload')]
    public function test_an_image_without_a_matching_upload_is_left_where_its_name_puts_it(array $headers): void
    {
        $matches = (new CompanionImageMatcher(new CollectionsCleaningService))->match($headers, self::GROUP);

        $this->assertSame([], $matches);
    }

    public function test_the_setting_switches_the_grouping_off(): void
    {
        $this->store([
            self::header(100, '[1/2] - "Some.Release.1080p.mp4" yEnc'),
            self::header(101, '[2/2] - "00-thumbnail.jpg" yEnc'),
        ], new BinariesConfig(sqlChunkSize: 50, companionImages: false));

        $this->assertSame(2, DB::table('collections')->count());
    }

    /**
     * @param  list<array<string, mixed>>  $headers
     * @return array<int, int|string>
     */
    private function store(array $headers, ?BinariesConfig $config = null): array
    {
        return (new HeaderStorageService(config: $config ?? new BinariesConfig(sqlChunkSize: 50)))
            ->store($headers, ['id' => 1, 'name' => self::GROUP], true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function header(
        int $number,
        string $subject,
        int $part = 1,
        int $parts = 1,
        string $poster = 'poster@example.com',
        int $bytes = 100,
        int $postedAt = self::POSTED_AT,
    ): array {
        $full = $subject.' ('.$part.'/'.$parts.')';

        return [
            'Number' => $number,
            'Subject' => $full,
            'From' => $poster,
            'Date' => $postedAt,
            'Bytes' => $bytes,
            'Message-ID' => '<article'.$number.'@example.com>',
            'Xref' => 'news.example '.self::GROUP.':'.$number,
            'matches' => [0 => $full, 1 => $subject, 2 => $part, 3 => $parts],
        ];
    }
}
