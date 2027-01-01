<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Enums\SecondarySearchIndex;
use App\Services\Search\Drivers\ManticoreSearchDriver;
use App\Services\Search\Support\SearchFailureTracker;
use PDO;
use Tests\TestCase;

/** Explicit local integration run only. The normal PHPUnit suites mock search. */
final class ManticoreSearchQualityTest extends TestCase
{
    private PDO $server;

    /** @var array<string, string> */
    private array $tables = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->server = new PDO('mysql:host=127.0.0.1;port=9306');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->tables as $table) {
                $this->server->exec("DROP TABLE $table");
            }
        } finally {
            parent::tearDown();
        }
    }

    private function table(string $index, string $columns, string $values): void
    {
        $table = 'quality_'.bin2hex(random_bytes(8)).'_'.$index;
        $this->server->exec("CREATE TABLE $table ($columns) min_infix_len='2' index_field_lengths='1'");
        $this->tables[$index] = $table;
        $this->server->exec("INSERT INTO $table VALUES $values");
    }

    private function driver(): ManticoreSearchDriver
    {
        return new ManticoreSearchDriver(['host' => '127.0.0.1', 'port' => 9308, 'indexes' => $this->tables]);
    }

    public function test_release_names_suggestions_and_stable_pages(): void
    {
        $this->table('releases', 'searchname text, name text, plainsearchname text, filename text, fromname text, postdate_ts bigint, passwordstatus bigint',
            "(1,'It.The.Matrix.WEB-DL.H.265.DDP5.1','','','movie.mkv','Poster',12,0),
             (2,'It.The.Matrix.S07E01.1080p','','','','',12,0),
             (3,'Italian.The.Matrix.WEB.Extra.DL.H.Audio.265.DDP5.0.1','','','','',14,0),
             (4,'It.The.Matrix.WEB-DL.H.265.DDP5.1','','','','',15,2),
             (5,'Über.S07.720p','','','','',16,0)");
        $driver = $this->driver();
        $search = fn (string $name, int $limit = 20, int $offset = 0) => $driver->searchReleasesFiltered([
            'phrases' => $name, 'partial_release_name' => true,
        ], $limit, $offset);

        self::assertSame([1], $driver->searchReleasesFiltered([
            'phrases' => ['searchname' => 'It', 'filename' => 'movie', 'fromname' => 'Poster'],
            'partial_release_name' => true,
        ], 10)['ids']);
        self::assertSame([2], $search('It', 1)['ids']);
        self::assertSame([1], $search('It', 1, 1)['ids']);
        self::assertSame(2, $search('It')['total']);
        self::assertSame([3, 2, 1], $search('*it*')['ids']);
        self::assertSame([5], $search('Über S07')['ids']);
        self::assertSame([], $search('The Matrix S08')['ids']);
        self::assertSame([1], $search('"WEB DL"')['ids']);
        self::assertSame([1], $search('It.The.Matrix.WEB-DL.H.265.DDP5.1')['ids']);
        self::assertSame('The Matrix', $driver->suggest('The matrxi')[0]['suggest']);
        self::assertSame([], $driver->suggest('Other matrxi'));
        self::assertSame('matrix', $driver->suggest('matrx')[0]['suggest']);
        self::assertSame([2, 1], $search('It The Matrix')['ids']);
        self::assertContains('It The Matrix', array_column($driver->autocomplete('It The Mat'), 'suggest'));
    }

    public function test_start_anchor_filters_before_pagination(): void
    {
        $this->table('releases', 'searchname text, name text, plainsearchname text, filename text, fromname text, postdate_ts bigint, passwordstatus bigint',
            "(1,'It.Follows.2014','','','','',11,0),
             (2,'Let.It.Follow.2014','','','','',12,0),
             (3,'Italian.2014','','','','',13,0),
             (4,'[IT].Chapter.Two.2019','','','','',14,0)");
        $driver = $this->driver();
        $search = fn (string $name, int $limit = 20, int $offset = 0) => $driver->searchReleasesFiltered([
            'phrases' => ['searchname' => $name], 'partial_release_name' => true,
        ], $limit, $offset);

        self::assertSame([4, 2, 1], $search('it')['ids']);
        self::assertSame([4, 1], $search('^it')['ids']);
        self::assertSame(2, $search('^it', 1)['total']);
        self::assertSame([1], $search('^it', 1, 1)['ids']);
        self::assertSame([4, 3, 1], $search('^it*')['ids']);
        self::assertSame([1], $search('^"It Follows"')['ids']);
        self::assertSame([4], $search('^it -2014')['ids']);
    }

    public function test_native_expressions_retain_their_meaning_and_filters(): void
    {
        $this->table('releases', 'searchname text, name text, plainsearchname text, filename text, fromname text, postdate_ts bigint, passwordstatus bigint',
            "(1,'Blue.Moon','','','sample.mkv','',11,0),
             (2,'Moon.Blue','','','','',12,0),
             (3,'Blue.New.Moon.Rising','','','','',13,0),
             (4,'Blue','','','','',14,0),
             (5,'Blue.Moon','','','sample.mkv','',15,2),
             (6,'Another.Blue.Moon','','','','',16,0)");
        $driver = $this->driver();
        $search = fn (string $name) => $driver->searchReleasesFiltered([
            'phrases' => ['searchname' => $name], 'partial_release_name' => true,
        ], 20);

        self::assertSame([6, 1], $search('Moon$')['ids']);
        self::assertSame([1], $search('"^Blue Moon$"')['ids']);
        self::assertSame([1], $search('^"Blue Moon"')['ids']);
        self::assertSame([6, 3, 1], $search('Blue << Moon')['ids']);
        self::assertSame([6, 3, 2, 1], $search('"Blue Moon"~3')['ids']);
        self::assertSame([6, 3, 2, 1], $search('"Blue Moon Yellow"/2')['ids']);
        self::assertSame([6, 2, 1], $search('Blue NEAR/1 Moon')['ids']);
        self::assertSame([6, 4, 3, 2, 1], $search('Blue MAYBE Moon')['ids']);
        self::assertSame([6, 3, 2, 1], $search('M?on')['ids']);
        self::assertSame([1], $search('@filename sample')['ids']);
        self::assertSame([4, 3, 1], $search('@searchname[1] blue')['ids']);
        self::assertSame([6, 5, 1], $driver->searchReleases('Moon$ -absent', 20));
        self::assertSame([], $driver->autocomplete('Blue << Mo'));
        self::assertSame([], $driver->suggest('Blue MAYBE Moon'));
        self::assertSame([], $driver->searchReleasesFiltered([
            'phrases' => ['searchname' => 'Moon$', 'filename' => 'sample', 'fromname' => 'Blue'],
        ], 20)['ids']);
        $tracker = app(SearchFailureTracker::class);
        self::assertSame(0, $tracker->count());
        foreach (['Blue |', '-Blue', '^*', 'Blue) | (Moon', '@passwordstatus Blue'] as $invalid) {
            $result = $search($invalid);
            self::assertSame([], $result['ids'], $invalid);
            self::assertTrue($result['available'] ?? true);
        }
        self::assertSame(0, $tracker->count());
    }

    public function test_metadata_candidates_are_scoped_before_limiting(): void
    {
        $this->table('music', 'title text, artist text', "(1,'Summer','River'), (2,'River','Summer')");
        $this->table('books', 'title text, author text', "(1,'Summer','River'), (2,'River','Summer')");
        $this->table('console', 'title text, platform string', "(1,'Summer','PS5'), (2,'Summer PS5','PS4')");
        $this->table('anime', 'title text, anidbid integer', "(1,'Summer',1), (2,'Summer',2), (3,'Summer Days',2)");
        $this->table('movies', 'title text, actors text, director text, genre text, plot text', "(1,'Summer','Cast','Director','Drama',''), (2,'Summer Moon','Other','Cast','Drama','')");
        $this->table('tvshows', 'title text', "(1,'Summer'), (2,'Summer Moon')");
        $this->table('games', 'title text', "(1,'Spider-Man'), (2,'Spider World')");
        $this->table('steam', 'name text', "(1,'Spider-Man'), (2,'Other World')");
        $driver = $this->driver();
        self::assertSame([1], $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Music, ['artist' => 'River', 'title' => 'Summer'], 1));
        self::assertSame([1], $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Books, ['author' => 'River'], 1, 'Summer'));
        self::assertSame([1], $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Console, ['platform' => 'PS5', 'title' => 'Summer'], 1));
        self::assertSame([1], $driver->searchSecondaryIdsByFields(SecondarySearchIndex::Console, ['platform' => 'PS5'], 1));
        self::assertSame([2, 1], $driver->searchAnimeTitle('Summer', 2));
        self::assertSame([1], array_map('intval', $driver->searchMovies('Summer', 1)['id']));
        self::assertSame([1], $driver->searchMoviesByFields(['title' => 'Summer', 'actors' => 'Cast', 'director' => 'Director', 'genre' => 'Drama'])['movieinfo_ids']);
        self::assertSame([1], array_map('intval', $driver->searchTvShows('Summer', 1)['id']));
        self::assertSame([1], $driver->searchSecondary(SecondarySearchIndex::Games, 'Spider-Man')['id']);
        self::assertSame([2, 1], $driver->searchSecondary(SecondarySearchIndex::Steam, 'Spider | Other')['id']);
    }
}
