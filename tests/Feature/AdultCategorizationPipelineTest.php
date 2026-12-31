<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Services\Categorization\CategorizationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdultCategorizationPipelineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('usenet_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        DB::table('usenet_groups')->insert([
            ['id' => 1, 'name' => 'alt.binaries.erotica'],
            ['id' => 2, 'name' => 'alt.binaries.misc'],
            ['id' => 3, 'name' => 'alt.binaries.multimedia.erotica.anime'],
        ]);
    }

    /** @return array<string, array{string, int}> */
    public static function mainstreamReleases(): array
    {
        return [
            'toy' => ['Toy.Story.1995.1080p.BluRay.x264-GRP', Category::MOVIE_ROOT],
            'private' => ['Saving.Private.Ryan.1998.PROPER.UHD.BluRay.2160p.x265-GRP', Category::MOVIE_ROOT],
            'virgin' => ['The.40.Year.Old.Virgin.2005.Unrated.REPACK.UHD.BluRay.2160p.x265-GRP', Category::MOVIE_ROOT],
            'bang' => ['Kiss.Kiss.Bang.Bang.1966.MULTi.TRUEFRENCH.UHD.BluRay.2160p', Category::MOVIE_ROOT],
            'wicked' => ['Wicked.2024.REPACK.UHD.BluRay.2160p.x265-GRP', Category::MOVIE_ROOT],
            'quest' => ['Galaxy.Quest.1999.1080p.BluRay.x264-GRP', Category::MOVIE_ROOT],
            'of prefix' => ['Of.Mice.and.Men.1992.718p.TUBI.WEB-DL.AAC.H.264-GRP', Category::MOVIE_ROOT],
            'release team' => ['Deux.Pianos.2025.480p.BluRay.x264-HANDJOB', Category::MOVIE_ROOT],
            'episode title' => ['South.Park.S01E01.Cartman.Gets.An.Anal.Probe.2160p.WEB-DL.H.265-GRP', Category::TV_ROOT],
            'sex' => ['Sex.and.the.City.S02E09.German.DL.1080p.WebHD.h264-GRP', Category::TV_ROOT],
            'season pack' => ['Virgin.River.S03.1080p.AMZN.WEB-DL.H.264-GRP', Category::TV_ROOT],
            'skip marker' => ['Teen.Titans.Go.S09E07.1080p.AMZN.WEB-DL.H.264-GRP', Category::TV_ROOT],
            'deeper' => ['Puffin.Rock.S02E23.Diving.Deeper.REPACK.1080p.WEBRip.x265-GRP', Category::TV_ROOT],
            'anime' => ['BanG.Dream.Yume.Mita.S01E01.REPACK.1080p.CR.WEB-DL.H.264-GRP', Category::TV_ROOT],
            'daily show' => ['Carson.Daly.2019.05.16.Lance.Reddick.720p.WEB.x264-GRP', Category::TV_ROOT],
            'music' => ['Artist-Going_Deeper-16BIT-WEB-FLAC-2026-GRP', Category::MUSIC_ROOT],
            'audiobook' => ['Private.Eye.Audiobook.Unabridged.M4B', Category::MUSIC_ROOT],
            'game' => ['Private.Island-TENOKE', Category::PC_ROOT],
            'console' => ['Wicked.Racing.PS4.CUSA12345', Category::GAME_ROOT],
        ];
    }

    #[DataProvider('mainstreamReleases')]
    public function test_mainstream_evidence_survives_normalization_and_cross_posts(string $name, int $root): void
    {
        foreach ([2, 1] as $group) {
            $result = app(CategorizationService::class)->determineCategory($group, $name, debug: true);
            $this->assertSame($root, intdiv($result['categories_id'], 1000) * 1000, $name.' in '.$result['debug']['group_name'].' matched '.$result['debug']['matched_by']);
        }
    }

    public function test_archive_document_evidence_survives_an_adult_group_cross_post(): void
    {
        $result = app(CategorizationService::class)->determineCategory(1, 'Private.Eye.Novel.2025.EPUB', contentFileName: 'book.epub');
        $this->assertSame(Category::BOOKS_EBOOK, $result['categories_id']);
    }

    public function test_dated_site_variants_need_group_date_and_quality(): void
    {
        $service = app(CategorizationService::class);
        foreach (['BellesaHouse', 'BrazzersExxtra', 'Lesbea', 'Frolic.Me', 'Straplez', 'Backroom-Casting-Couch',
            'Czech_Sex_Casting', 'Gloryhole Swallow', 'ExploitedCollegeGirls', 'NetVideoGirls', 'MilfInMyBed', 'MomWantsToBreed'] as $site) {
            $title = $site.'.First.Last.S02E02.2026.10.27.1080p.WEB.x264';
            $this->assertSame(Category::XXX_HD, $service->determineCategory(1, $title)['categories_id'], $title);
        }

        foreach ([[2, 'Lesbea.Title.S02E02.2026.10.27.1080p.WEB.x264'], [1, 'Lesbea.Title.S02E02.1080p.WEB.x264'],
            [1, 'Lesbea.Title.S02E02.2026.10.27.HDTV.x264'], [1, 'LesbeaOther.Title.S02E02.2026.10.27.1080p.WEB.x264']] as [$group, $name]) {
            $this->assertSame(Category::TV_ROOT, intdiv($service->determineCategory($group, $name)['categories_id'], 1000) * 1000, $name);
        }
    }

    public function test_misc_imports_require_specific_evidence_to_change_category(): void
    {
        $service = new CategorizationService;
        foreach ([Category::OTHER_MISC, Category::OTHER_HASHED] as $supplied) {
            foreach ([
                [1, 'WAG.001.1080p', Category::XXX_JAV],
                [2, 'ABF.414.1080p', Category::XXX_JAV],
                [2, 'It.2017.1080p', Category::MOVIE_HD],
                [2, 'TORTURETWINN-FEELER-24BIT-WEB-FLAC-2026-JADED', Category::MUSIC_LOSSLESS],
                [2, 'Pluralsight.Building.Reliable.AI-Enabled.Java.Applications.2026.BOOKWARE-GETH', Category::PC_ISO],
                [1, 'Bare.Title', $supplied],
                [1, 'd41d8cd98f00b204e9800998ecf8427e', $supplied],
                [2, 'WAG.001.1080p', $supplied],
                [2, 'Richie.Rich.1994', $supplied],
                [3, 'Bare.Title', $supplied],
                [2, 'Film.2026.1080p.2160p.BluRay', $supplied],
            ] as [$group, $name, $expected]) {
                self::assertSame($expected, $service->determineImportedCategory($supplied, $group, $name, '', ''), $name);
            }
        }
    }

    public function test_specialized_signals_and_hash_lock_survive_the_default_pipeline(): void
    {
        $service = app(CategorizationService::class);
        foreach ([
            [1, 'First.Last.1080p-11_videos_pack', Category::XXX_PACK],
            [1, 'First.Last.2700p_VR', Category::XXX_VR],
            [1, 'Title.-.S02E03.-.First.Last.-.2025-02-01', Category::XXX_OTHER],
            [1, 'First.Last.PictureSets [05/85] - "First.Last.PictureSets.7z.005"', Category::XXX_IMAGESET],
            [2, 'XXX.Private.S01E02.1080p.WEB-DL.x264', Category::XXX_HD],
            [2, 'Brazzers.S01E02.2160p.WEB-DL.x265', Category::XXX_UHD],
            [2, 'Wicked.24.01.15.First.Last.720p', Category::XXX_HD],
            [2, 'OnlyFans.Creator.S01E02.2160p.WEB-DL', Category::XXX_ONLYFANS],
            [2, 'Private.Strategy.Guide.2026.PDF', Category::BOOKS_EBOOK],
            [2, 'MLB.2026.08.05.Toronto.Blue.Jays.vs.Houston.Astros.1080p.WEB.h264-GRP', Category::TV_SPORT],
            [2, 'SPFL.2026.07.18.Dundee.United.vs.Arbroath.720p.WEB.h264-GRP', Category::TV_HD],
            [2, 'Olympics.2026.02.14.Toy.Story.1080p.WEB-DL', Category::TV_SPORT],
            [3, 'BanG.Dream.S01E01.1080p.WEB-DL.x264-SubsPlease', Category::TV_ANIME],
            [1, 'ABCDEFGH1234567890XY', Category::OTHER_HASHED],
        ] as [$group, $name, $expected]) {
            $this->assertSame($expected, $service->determineCategory($group, $name)['categories_id'], $name);
        }
    }
}
