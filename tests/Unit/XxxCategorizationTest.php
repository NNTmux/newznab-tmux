<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Services\Categorization\Categorizers\XxxCategorizer;
use App\Services\Categorization\Pipes\BookPipe;
use App\Services\Categorization\Pipes\CategorizationPassable;
use App\Services\Categorization\Pipes\ConsolePipe;
use App\Services\Categorization\Pipes\GroupNamePipe;
use App\Services\Categorization\Pipes\MiscPipe;
use App\Services\Categorization\Pipes\MiscSafetyNetPipe;
use App\Services\Categorization\Pipes\MoviePipe;
use App\Services\Categorization\Pipes\MusicPipe;
use App\Services\Categorization\Pipes\PcPipe;
use App\Services\Categorization\Pipes\TvPipe;
use App\Services\Categorization\Pipes\XxxPipe;
use App\Services\Categorization\ReleaseContext;
use App\Services\NameFixing\Extractors\ObfuscatedSubjectExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class XxxCategorizationTest extends TestCase
{
    /**
     * @return list<object>
     */
    private function buildPipes(): array
    {
        return [
            new MiscPipe,
            new GroupNamePipe,
            new XxxPipe,
            new TvPipe,
            new MoviePipe,
            new BookPipe,
            new MusicPipe,
            new PcPipe,
            new ConsolePipe,
            new MiscSafetyNetPipe,
        ];
    }

    private function runPipeline(string $releaseName, string $groupName = ''): CategorizationPassable
    {
        $context = new ReleaseContext(
            releaseName: $releaseName,
            groupId: 0,
            groupName: $groupName,
            poster: '',
        );

        $passable = new CategorizationPassable($context, debug: true);
        $pipes = $this->buildPipes();

        foreach ($pipes as $pipe) {
            $passable = $pipe->handle($passable, fn ($p) => $p);
        }

        return $passable;
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function vrReleasesProvider(): array
    {
        return [
            'StockingsVR GearVR release' => [
                'StockingsVR.com.Lady.Lyne.You.Can.Watch.with.DD.Cup.Lady.Lyne.GearVR.1080p',
                Category::XXX_VR,
                'vr_site',
            ],
            'Known VR site with VR180' => [
                'SexBabesVR.23.10.20.Virtual.Reality.VR180.3D.SBS.2160p-VRSins',
                Category::XXX_VR,
                'vr_site',
            ],
            'Generic VR site with GearVR' => [
                'SomeNewSiteVR.com.Performer.GearVR.1080p',
                Category::XXX_VR,
                'vr_site_generic',
            ],
            'VR device with known studio' => [
                'Brazzers.24.01.15.Performer.Oculus.Quest3.1080p',
                Category::XXX_VR,
                'vr_device',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function nonVrReleasesProvider(): array
    {
        return [
            'Regular movie release' => [
                'Some.Movie.2024.1080p.BluRay.x264-GROUP',
                Category::MOVIE_HD,
            ],
        ];
    }

    #[DataProvider('vrReleasesProvider')]
    public function test_vr_releases_are_categorized_as_xxx_vr(string $releaseName, int $expectedCategoryId, string $expectedMatchedBy): void
    {
        $categorizer = new XxxCategorizer;
        $context = new ReleaseContext(releaseName: $releaseName, groupId: 0);
        $result = $categorizer->categorize($context);

        $this->assertTrue($result->isSuccessful(), "Expected successful match for: {$releaseName}");
        $this->assertSame($expectedCategoryId, $result->categoryId, "Wrong category for: {$releaseName}");
        $this->assertSame($expectedMatchedBy, $result->matchedBy, "Wrong matched_by for: {$releaseName}");
    }

    #[DataProvider('vrReleasesProvider')]
    public function test_vr_releases_through_full_pipeline(string $releaseName, int $expectedCategoryId, string $expectedMatchedBy): void
    {
        $passable = $this->runPipeline($releaseName);

        $this->assertSame($expectedCategoryId, $passable->bestResult->categoryId, "Pipeline wrong category for: {$releaseName}");
        $this->assertSame($expectedMatchedBy, $passable->bestResult->matchedBy, "Pipeline wrong matched_by for: {$releaseName}");
    }

    #[DataProvider('nonVrReleasesProvider')]
    public function test_non_vr_releases_are_not_categorized_as_xxx_vr(string $releaseName, int $expectedCategoryId): void
    {
        $passable = $this->runPipeline($releaseName);

        $this->assertNotSame(Category::XXX_VR, $passable->bestResult->categoryId, "Should not be XXX VR: {$releaseName}");
        $this->assertSame($expectedCategoryId, $passable->bestResult->categoryId, "Wrong category for: {$releaseName}");
    }

    public function test_lady_lyne_dotted_name_is_recognized_as_adult(): void
    {
        $categorizer = new XxxCategorizer;
        $context = new ReleaseContext(
            releaseName: 'Lady.Lyne.24.01.15.Performer.Title.1080p',
            groupId: 0,
        );
        $result = $categorizer->categorize($context);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(Category::XXX_HD, $result->categoryId);
    }

    public function test_lady_and_lyne_as_separate_tokens_do_not_trigger_xxx(): void
    {
        $categorizer = new XxxCategorizer;
        $context = new ReleaseContext(
            releaseName: 'The.Lady.and.the.Lyne.2022.1080p.WEB-DL.x264-GROUP',
            groupId: 0,
        );
        $result = $categorizer->categorize($context);

        $this->assertFalse($result->isSuccessful());
    }

    public function test_resolved_sdx264xxx_name_remains_in_the_xxx_sd_category(): void
    {
        $categorizer = new XxxCategorizer;
        $context = new ReleaseContext(
            releaseName: 'Watch4Beauty.2016.03.21.Sapphira.Interview.XXX.SD.x264-SDX264XXX',
            groupId: 0,
        );

        $result = $categorizer->categorize($context);

        $this->assertTrue($result->isSuccessful());
        $this->assertSame(Category::XXX_SD, $result->categoryId);
        $this->assertSame('sd', $result->matchedBy);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function jacquieEtMichelReleasesProvider(): array
    {
        return [
            'VFF 2160p' => ['JacquieEtMichelTV.Angel.26.10.10.VFF.2160p.WEB.AAC.2.0.x264.NOTAG', Category::XXX_UHD],
            'VFF 720p' => ['JacquieEtMichelTV.Helena.26.09.29.VFF.720p.WEB.AAC.2.0.x264.NOTAG', Category::XXX_HD],
            'VFF 720p space separated' => ['JacquieEtMichelTV Helena 26 09 29 VFF 720p WEB AAC 2 0 x264 NOTAG', Category::XXX_HD],
            'VFF 576p' => ['JacquieEtMichelTV.Helena.26.09.29.VFF.576p.WEB.AAC.2.0.x264.NOTAG', Category::XXX_SD],
            'VFF 360p' => ['JacquieEtMichelTV.Helena.26.09.29.VFF.360p.WEB.AAC.2.0.x264.NOTAG', Category::XXX_SD],
        ];
    }

    #[DataProvider('jacquieEtMichelReleasesProvider')]
    public function test_jacquie_et_michel_releases_are_recognized_without_a_group(string $releaseName, int $expectedCategoryId): void
    {
        $result = (new XxxCategorizer)->categorize(new ReleaseContext(releaseName: $releaseName, groupId: 0));

        $this->assertTrue($result->isSuccessful());
        $this->assertSame($expectedCategoryId, $result->categoryId);
    }

    #[DataProvider('jacquieEtMichelReleasesProvider')]
    public function test_jacquie_et_michel_releases_are_categorized_as_xxx(string $releaseName, int $expectedCategoryId): void
    {
        $passable = $this->runPipeline($releaseName, 'alt.binaries.erotica.erotica');

        $this->assertSame($expectedCategoryId, $passable->bestResult->categoryId, "Wrong category for: {$releaseName}");
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function categoryDefinitionsProvider(): array
    {
        return [
            'SD by resolution' => ['Brazzers.23.11.15.Model.Name.XXX.480p.MP4-KTR', Category::XXX_SD],
            'SD by legacy codec' => ['XXX.Model.Name.Hardcore.Scene.XviD-GROUP', Category::XXX_SD],
            'DVDRip is SD video, not a DVD' => ['XXX.Some.Movie.Title.DVDRip.x264-GROUP', Category::XXX_SD],
            'HD' => ['Brazzers.23.11.15.Model.Name.XXX.1080p.MP4-KTR', Category::XXX_HD],
            'UHD' => ['Brazzers.23.11.15.Model.Name.XXX.2160p.MP4-KTR', Category::XXX_UHD],
            'highest resolution wins' => ['XXX.Model.Name.Scene.1080p.2160p.MP4-GROUP', Category::XXX_UHD],
            'VR' => ['SexBabesVR.23.10.20.Virtual.Reality.VR180.3D.SBS.2160p-VRSins', Category::XXX_VR],
            'OnlyFans' => ['OF.Creator.Title.1080p', Category::XXX_ONLYFANS],
            'JAV label code' => ['SSIS-123.Model.Name.1080p', Category::XXX_JAV],
            'JAV studio' => ['10musume.121025.01.Model.Name.1080p', Category::XXX_JAV],
            'JAV FC2' => ['FC2-PPV-1234567.Model.1080p', Category::XXX_JAV],
            'JAV token' => ['XXX.JAV.Uncensored.Model.Name.1080p', Category::XXX_JAV],
            'Pack' => ['XXX.Studio.Megapack.1080p', Category::XXX_PACK],
            'Pack by clip count' => ['XXX.Model.Name.50.Clips.1080p', Category::XXX_PACK],
            'ImgSet' => ['XXX.Studio.Model.Name.Imageset', Category::XXX_IMAGESET],
            'OnlyFans photo set is an ImgSet' => ['OF.Creator.Photoset.1080p', Category::XXX_IMAGESET],
            'DVD image' => ['XXX.Studio.Movie.Title.DVDR-GROUP', Category::XXX_DVD],
            'DVD9 structure' => ['XXX.Movie.Title.NTSC.DVD9-GROUP', Category::XXX_DVD],
            'Other without resolution' => ['Brazzers.23.11.15.Model.Name.XXX.MP4-KTR', Category::XXX_OTHER],
            'Other WEB-DL without resolution' => ['XXX.Model.Name.Scene.WEB-DL-GROUP', Category::XXX_OTHER],
        ];
    }

    #[DataProvider('categoryDefinitionsProvider')]
    public function test_releases_follow_the_xxx_category_definitions(string $releaseName, int $expectedCategoryId): void
    {
        foreach (['', 'alt.binaries.erotica.erotica'] as $groupName) {
            $this->assertSame(
                $expectedCategoryId,
                $this->runPipeline($releaseName, $groupName)->bestResult->categoryId,
                "Wrong category for: {$releaseName} in group '{$groupName}'"
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonJavReleasesProvider(): array
    {
        return [
            'unknown label code' => ['ABCD-123.Model.Name.XXX.1080p'],
            'month in a date' => ['XXX.Model.Name.15-JUL-2023.1080p'],
            'Tokyo as a word' => ['XXX.Tokyo.Hot.Nights.Model.1080p'],
        ];
    }

    #[DataProvider('nonJavReleasesProvider')]
    public function test_jav_requires_positive_identification(string $releaseName): void
    {
        $this->assertNotSame(Category::XXX_JAV, $this->runPipeline($releaseName)->bestResult->categoryId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adultGroupJavCodesProvider(): array
    {
        return [
            'known label' => ['CAWB.082.1080p'],
            'tag joined to the code' => ['SNIS.872_LTX.1080p'],
            'code followed by a title' => ['MIDA.459.The.Ultimate.Naked.Maid.1080p'],
            'resolution the HD check does not know' => ['CEMD.918.1088p'],
            'UHD' => ['SNOS.192.2160p'],
            'label that is an everyday word' => ['LOVE.234.720p'],
            'label unknown to the list' => ['ZZZZ.082.1080p'],
            'content id without a separator' => ['dasd00154.1080p'],
        ];
    }

    #[DataProvider('adultGroupJavCodesProvider')]
    public function test_product_codes_in_adult_groups_are_jav_as_posted_and_as_the_pipeline_normalizes_them(string $releaseName): void
    {
        $normalizedName = (new ObfuscatedSubjectExtractor)->extract($releaseName) ?? $releaseName;

        foreach ([$releaseName, $normalizedName] as $name) {
            $this->assertSame(
                Category::XXX_JAV,
                $this->runPipeline($name, 'alt.binaries.erotica.sheep')->bestResult->categoryId,
                "Wrong category for: {$name}"
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function knownJavLabelsProvider(): array
    {
        return [
            'dotted code' => ['MIDE.767.1080p'],
            'code as the pipeline normalizes it' => ['MIDE 767 1080p'],
            'hyphenated code of a label added from production' => ['CAWB-073.1080p'],
        ];
    }

    #[DataProvider('knownJavLabelsProvider')]
    public function test_known_jav_labels_are_recognized_outside_adult_groups(string $releaseName): void
    {
        $this->assertSame(Category::XXX_JAV, $this->runPipeline($releaseName)->bestResult->categoryId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adultGroupNonJavReleasesProvider(): array
    {
        return [
            'dated site clip with a four-digit year' => ['Men.2026.11.13.TY.Santana.Brex.Boogie.1080p'],
            'film with a year' => ['Milf.2026.1080p.Tagalog.WEB-DL.HEVC.x265-BONE'],
            'dated site clip with a two-digit year' => ['MissaX.23.12.24.Charlie.Forde.I.Did.This.For.You.XXX.1080p.HEVC.x265'],
            'numbered western clip with its date' => ['WUNF 203 - Emma Hix - 2016-12-03'],
            'site name ending in digits' => ['Trans500 - Bella and Mariana Pink 2wice the Love 1080p'],
        ];
    }

    #[DataProvider('adultGroupNonJavReleasesProvider')]
    public function test_dated_and_western_clips_in_adult_groups_are_not_jav(string $releaseName): void
    {
        $normalizedName = (new ObfuscatedSubjectExtractor)->extract($releaseName) ?? $releaseName;

        foreach ([$releaseName, $normalizedName] as $name) {
            $this->assertNotSame(
                Category::XXX_JAV,
                $this->runPipeline($name, 'alt.binaries.erotica.sheep')->bestResult->categoryId,
                "Wrong category for: {$name}"
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function codeShapedNamesOutsideAdultGroupsProvider(): array
    {
        return [
            'unknown label' => ['ZZZZ.082.1080p'],
            'label word inside a TV title' => ['Pawn.Stars.1201.720p.HDTV.x264-GRP'],
            'label word followed by a year' => ['STARS.2024.1080p.WEB-DL.x264-GRP'],
        ];
    }

    #[DataProvider('codeShapedNamesOutsideAdultGroupsProvider')]
    public function test_code_shaped_names_outside_adult_groups_are_not_jav(string $releaseName): void
    {
        $normalizedName = (new ObfuscatedSubjectExtractor)->extract($releaseName) ?? $releaseName;

        foreach ([$releaseName, $normalizedName] as $name) {
            $this->assertNotSame(
                Category::XXX_JAV,
                $this->runPipeline($name, 'alt.binaries.teevee')->bestResult->categoryId,
                "Wrong category for: {$name}"
            );
        }
    }

    public function test_french_movie_release_stays_in_movies_foreign(): void
    {
        $passable = $this->runPipeline('Some.Movie.2024.FRENCH.1080p.WEB-DL.x264-GROUP');

        $this->assertSame(Category::MOVIE_FOREIGN, $passable->bestResult->categoryId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlyFansReleasesProvider(): array
    {
        return [
            'screenshot Sadie' => ['OF.Sadie.Summers.NEW.TRADWIFE.BG.1080p'],
            'screenshot Dolly' => ['OF.Dolly.Orchid.Beautiful.Asian.Girl.With.Small.Tits.Shakes.Her.Ass.Nonstop.Until.I.Cum.1080p'],
            'screenshot Veronica' => ['OF.Theapolloshow.Veronica.Grace.1080p'],
            'screenshot Maya' => ['OF.Theapolloshow.Maya.Faye.1080p'],
            'lowercase' => ['of.Creator.Title.1080p'],
            'mixed case UHD' => ['oF.Creator.Title.2160p'],
            'no video hints' => ['OF.Creator.Title'],
            'HD studio match' => ['OF.Brazzers.Performer.Title.1080p'],
            'VR match' => ['OF.SexBabesVR.Creator.VR180.2160p'],
            'video pack' => ['OF.Creator.Pack.mp4'],
            'full site name' => ['OnlyFans.Creator.Title.1080p'],
            'hyphenated site name' => ['Only-Fans.Creator.Title.1080p'],
            'underscored site name' => ['Only_Fans.Creator.Title.1080p'],
            'spaced site name' => ['Only Fans Creator Title 1080p'],
        ];
    }

    #[DataProvider('onlyFansReleasesProvider')]
    public function test_onlyfans_releases_match_directly_and_through_the_pipeline(string $releaseName): void
    {
        $context = new ReleaseContext(releaseName: $releaseName, groupId: 0);
        $result = (new XxxCategorizer)->categorize($context);

        $this->assertTrue($context->hasAdultMarkers());
        $this->assertSame(Category::XXX_ONLYFANS, $result->categoryId);
        $this->assertSame(0.95, $result->confidence);
        $this->assertSame('onlyfans', $result->matchedBy);

        foreach (['', 'alt.binaries.erotica.erotica'] as $groupName) {
            $passable = $this->runPipeline($releaseName, $groupName);
            $this->assertSame(Category::XXX_ONLYFANS, $passable->bestResult->categoryId);
            $this->assertSame('onlyfans', $passable->bestResult->matchedBy);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonOnlyFansReleasesProvider(): array
    {
        return [
            'internal prefix' => ['Story.OF.Creator.1080p'],
            'different separator' => ['OF-Creator.1080p'],
            'longer word' => ['OFFER.Creator.1080p'],
            'leading whitespace' => [' OF.Creator.1080p'],
            'bracketed prefix' => ['[OF.Creator.1080p]'],
            'regular movie' => ['Some.Movie.2024.1080p.BluRay.x264-GROUP'],
            'photos' => ['OF.Creator.Photoset.1080p'],
            'pack without video hint' => ['OF.Creator.Pack.2160p'],
            'full name photos' => ['OnlyFans.Creator.Imageset'],
        ];
    }

    #[DataProvider('nonOnlyFansReleasesProvider')]
    public function test_unrelated_names_and_photo_packs_do_not_match_onlyfans(string $releaseName): void
    {
        $context = new ReleaseContext(releaseName: $releaseName, groupId: 0);
        $result = (new XxxCategorizer)->categorize($context);

        $this->assertNotSame(Category::XXX_ONLYFANS, $result->categoryId);
        foreach (['', 'alt.binaries.erotica.erotica'] as $groupName) {
            $this->assertNotSame(Category::XXX_ONLYFANS, $this->runPipeline($releaseName, $groupName)->bestResult->categoryId);
        }
    }
}
