<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Releases\AlternateRelease;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlternateReleaseTest extends TestCase
{
    /** @param array<string, mixed> $fields */
    private function release(string $name, int $category, array $fields = []): AlternateRelease
    {
        return new AlternateRelease((object) ($fields + [
            'id' => 1, 'searchname' => $name, 'categories_id' => $category,
            'imdbid' => null, 'tv_episodes_id' => 0, 'videos_id' => 0, 'anidbid' => 0,
            'predb_id' => 0, 'postdate' => '2026-01-01', 'size' => 100, 'completion' => 100, 'reports' => 0,
        ]));
    }

    /** @param array<string, mixed> $first
     * @param  array<string, mixed>  $second
     */
    #[DataProvider('pairs')]
    public function test_identity(int $category, string $failed, string $candidate, bool $matches, array $first = [], array $second = []): void
    {
        $rank = $this->release($failed, $category, $first)->rank($this->release($candidate, $category, $second));
        self::assertSame($matches, $rank !== null);
    }

    /** @return iterable<string, array<mixed>> */
    public static function pairs(): iterable
    {
        yield 'same movie' => [2040, 'Movie.Name.2022.1080p.WEB-DL', 'Movie_Name (2022) 1080p BluRay', true];
        yield 'translated title with same IMDb' => [2040, 'Movie.2022.4K', 'Film.2022.2160p', true, ['imdbid' => '0133093'], ['imdbid' => '00133093']];
        yield 'conflicting IMDb' => [2040, 'Film.2022.1080p', 'Film.2022.1080p', false, ['imdbid' => '0123456'], ['imdbid' => '0133093']];
        yield 'remake' => [2040, 'Film.1972.720p', 'Film.2022.720p', false];
        yield 'no year' => [2040, 'Film.1080p', 'Film.1080p', false];
        yield 'edition' => [2040, 'Film.2022.Extended.1080p', 'Film.2022.1080p', false];
        yield 'downgrade' => [2045, 'Film.2022.UHD', 'Film.2022.1080p', false];
        yield 'unknown replacement resolution' => [2040, 'Film.2022.1080p', 'Film.2022.BluRay', false];
        yield 'alternate numbering' => [5040, 'The.Show.S01E02.1080p', 'The Show 1x02 1080p', true];
        yield 'different episode' => [5040, 'Show.S01E02', 'Show.S01E03', false];
        yield 'other show' => [5040, 'Ghosts.US.S01E02', 'Ghosts.UK.S01E02', false];
        yield 'conflicting series' => [5040, 'Show.S01E02', 'Show.S01E02', false, ['videos_id' => 2], ['videos_id' => 3]];
        yield 'multi episode' => [5040, 'Show.S01E02E03.1080p', 'Show.S01E02-E03.1080p', true];
        yield 'first episode link' => [5040, 'Show.S01E02E03.1080p', 'Show.S01E02.1080p', false, ['tv_episodes_id' => 7], ['tv_episodes_id' => 7]];
        yield 'episode range' => [5040, 'Show.S01E02-05.1080p', 'Show.S01E02.1080p', false];
        yield 'two episodes vs inclusive range' => [5040, 'Show.S01E01E03', 'Show.S01E01-E03', false];
        yield 'adjacent pair' => [5040, 'Show.S01E01E02', 'Show.S01E01-02', true];
        yield 'split pack' => [5040, 'Show.S01.COMPLETE.Part.1', 'Show.S01.COMPLETE', false];
        yield 'season' => [5040, 'Show.S01.COMPLETE.1080p', 'Show Season 1 1080p', true];
        yield 'disc' => [5040, 'Show.S01D1', 'Show.S01', false];
        yield 'pack vs episode' => [5040, 'Show.S01', 'Show.S01E01', false];
        yield 'partial pack' => [5040, 'Show.S01.Part.1', 'Show.S01', false];
        yield 'daily' => [5040, 'Show.2026.03.02.1080p', 'Show 2026-03-02 1080p', true];
        yield 'different date' => [5040, 'Show.2026.03.02', 'Show.2026.03.01', false];
        yield 'anime' => [5070, '[A] Series - 07 [1080p]', '[B] Series - 07v2 [1080p]', true];
        yield 'anime episode' => [5070, '[A] Series - 07 [1080p]', '[B] Series - 08 [1080p]', false, ['anidbid' => 3], ['anidbid' => 3]];
        yield 'exact repost' => [3010, 'Artist.Title-Group', 'Artist_Title Group', true];
        yield 'not the same album' => [3010, 'Artist.Title-Group', 'Artist.Title.2-Group', false];
        yield 'preDB match' => [3010, 'Artist.Name', 'Artist.Other.Name', true, ['predb_id' => 2], ['predb_id' => 2]];
    }

    public function test_confirmed_identity_then_completion_size_date_and_id_break_ties(): void
    {
        $failed = $this->release('Film.2022.1080p', 2040, ['imdbid' => '0133093']);
        $previous = null;
        foreach ([
            ['reports' => 1, 'imdbid' => '0133093'],
            ['completion' => 98],
            ['completion' => 0],
            ['size' => 200],
            ['postdate' => '2025-01-01'],
            ['id' => 1],
            ['id' => 2],
            ['imdbid' => '0133093', 'completion' => 80],
        ] as $fields) {
            $rank = $failed->rank($this->release('Film.2022.1080p', 2040, $fields));
            self::assertNotNull($rank);
            if ($previous !== null) {
                self::assertGreaterThan($previous, $rank);
            }
            $previous = $rank;
        }
    }

    public function test_matching_characteristics_outrank_newer_corrected_releases(): void
    {
        $failed = $this->release('Film.2022.German.1080p.WEB-DL.x265.DV.Atmos', 2040);
        $best = $failed->rank($this->release('Film.2022.Deutsch.1080p.WEBDL.HEVC.DV.Atmos', 2040));
        foreach (['French.1080p.WEBDL.HEVC.DV.Atmos', 'German.1080p.BluRay.HEVC.DV.Atmos', 'German.1080p.WEBDL.AVC.SDR.AAC'] as $tags) {
            $worse = $failed->rank($this->release('Film.2022.'.$tags.'.REPACK', 2040, ['postdate' => '2026-12-20']));
            self::assertNotNull($worse);
            self::assertGreaterThan($worse, $best);
        }
    }
}
