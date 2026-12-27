<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Services\Categorization\Categorizers\PcCategorizer;
use App\Services\Categorization\ReleaseContext;
use App\Services\GamesTitleParser;
use App\Services\NameFixing\Checkers\GameNameChecker;
use App\Services\NameFixing\Extractors\FileNameExtractor;
use App\Services\NameFixing\Extractors\NfoNameExtractor;
use App\Services\NameFixing\FileNameCleaner;
use App\Services\NameFixing\PcGameReview;
use App\Services\NameFixing\PredbMatchSelector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PcGameEvidenceTest extends TestCase
{
    public function test_game_names_are_preserved_while_lookup_names_are_cleaned(): void
    {
        $checker = new GameNameChecker;
        $cleaner = new FileNameCleaner;
        foreach (['Starfield-RUNE', 'Northgard.Definitive.Edition.v4.3.29.43348-I_KnoW', 'Alchemy.Factory.Update.v1.1.5035-TENOKE',
            'Game.Name.Update.v1.2-PLAZA', 'Awesome.Game.REPACK-FitGirl', 'Some.Game-ALiAS', 'Game.Title.DLC-OUTLAWS'] as $title) {
            self::assertSame($title, $checker->check((object) [], $title)?->newName);
            self::assertSame($title, $cleaner->formatSearchName($title.'.iso'));
            self::assertSame($title, (new FileNameExtractor)->extractFromFile($title.'.iso')?->newName);
            self::assertSame($title, (new NfoNameExtractor)->checkForGame("Release\n".$title."\n")?->newName);
        }
        self::assertSame('Northgard', (new GamesTitleParser)->parse('Northgard.Definitive.Edition.v4.3.29.43348-I KnoW')['title']);
    }

    public function test_generic_groups_or_non_games_do_not_win_even_in_a_game_group(): void
    {
        $pc = new PcCategorizer;
        foreach (['Marry Christmas 2024 German 1080p AVC-P2P', 'Film.2024.1080p.BluRay.x264-iNTERNAL', 'Music.2026.FLAC-PLAZA',
            'PC Gamer Issue 185 (March 2009)', 'PC Games Vol 4 No 08 (1997)', 'Show.S02E03-PLAZA', 'Update v1.0 NSW-SUXXORS'] as $title) {
            self::assertNotSame(Category::PC_GAMES, $pc->categorize(new ReleaseContext($title, 0, 'alt.binaries.games.pc'))->categoryId, $title);
        }
        foreach (['Some.Title-P2P', 'Film-iNTERNAL', 'PC Gamer'] as $title) {
            self::assertNotSame(Category::PC_GAMES, $pc->categorize(new ReleaseContext($title, 0))->categoryId);
        }
        foreach (['avi', 'mp4', 'flac', 'pdf'] as $extension) {
            $context = new ReleaseContext('Resident.Evil.7.Biohazard-CPY', 0, 'alt.binaries.games.pc', contentExtension: $extension);
            self::assertNotSame(Category::PC_GAMES, $pc->categorize($context)->categoryId);
        }
    }

    public function test_content_filters_run_before_ranking_and_do_not_hide_a_lower_scoring_movie(): void
    {
        $selector = new PredbMatchSelector;
        $game = ['id' => 1, 'title' => 'Borderlands.The.Pre.Sequel.MULTi8.MARRY.CHRISTMAS-PLAZA', 'filename' => '', 'source' => '#pre@corrupt'];
        self::assertNull($selector->selectBestMatch('Marry Christmas', [$game]));
        self::assertNull($selector->selectBestMatch('Marry Christmas', [['title' => 'Unrelated.Long.Name.Marry.Christmas.Special-GRP']]));
        $game['filename'] = 'Marry Christmas.avi';
        $film = ['id' => 2, 'title' => 'Marry.Christmas.2024.German.1080p.BluRay.x264-GRP'];
        self::assertSame(2, $selector->selectBestMatch('Marry Christmas', [$game, $film], 'Marry Christmas.avi')['id'] ?? null);
        foreach (['Parasite.flac' => 'Parasite-TENOKE', 'Doors.pdf' => 'Doors-ALiAS', 'Resident Evil 7.mp4' => 'Resident.Evil.7.Biohazard-CPY'] as $file => $title) {
            self::assertNull($selector->selectBestMatch(pathinfo($file, PATHINFO_FILENAME), [['title' => $title, 'filename' => $file]], $file));
        }
    }

    /** @return iterable<string,array{string,list<string>,?int,?string}> */
    public static function contents(): iterable
    {
        yield 'movie' => ['(Resident Evil Apocalypse) [03/50] - "Resident Evil Apocalypse 2004 1080p h265.part02.rar" yEnc', ['Resident Evil 2.mp4'], Category::MOVIE_HD, 'Resident Evil Apocalypse 2004 1080p h265'];
        yield 'another movie' => ['(Resident Evil Welcome to Raccoon City) [01/28] - "Resident Evil Welcome to Raccoon City 2021 1080p h265.par2" yEnc', ['Resident Evil 7.mp4'], Category::MOVIE_HD, 'Resident Evil Welcome to Raccoon City 2021 1080p h265'];
        yield 'album' => ['[1/5] - "Rachel.Chinouriri.-.I.Think.I.Spoke.Too.Soon.(2026).CD.FLAC.par2" yEnc', ['01..Intro.flac', '10..Parasite.flac'], Category::MUSIC_LOSSLESS, 'Rachel Chinouriri - I Think I Spoke Too Soon (2026) CD FLAC'];
        yield 'manual' => ['hash', ['Manual Alfa Romeo 155/Body/Doors.pdf'], Category::BOOKS_EBOOK, 'Manual Alfa Romeo 155'];
        yield 'strategy' => ['[Retromags.com] Red Baron II - The Official Strategy Guide (1997) [PC]', ['Red Baron II - The Official Strategy Guide (1997) [PC].cbz'], Category::BOOKS_EBOOK, 'Red Baron II - The Official Strategy Guide (1997) [PC]'];
        yield 'game extras' => ['Game.Title-PLAZA', ['Guide.pdf', 'Trailer.mp4', 'Intro.flac', 'setup.exe'], null, null];
        yield 'game data and manual' => ['Unknown', ['Game Manual.pdf', 'content.pak'], null, null];
        yield 'unknown' => ['Unclear', ['Doors.pdf'], null, null];
        yield 'mixed' => ['Unclear', ['PC Gamer Issue 185 (March 2009).cbz', 'Intro.flac'], null, null];
    }

    /** @param list<string> $files */
    #[DataProvider('contents')]
    public function test_payload_review(string $subject, array $files, ?int $category, ?string $title): void
    {
        $result = PcGameReview::inspect((object) ['name' => $subject, 'groups_id' => 1], $files, true);
        self::assertSame($category, $result->category, $result->reason);
        self::assertSame($title, $result->title);
    }
}
