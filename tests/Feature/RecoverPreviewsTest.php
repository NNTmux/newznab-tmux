<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\Search;
use App\Services\AdditionalProcessing\Config\ProcessingConfiguration;
use App\Services\AdditionalProcessing\MediaExtractionService;
use App\Services\AdditionalProcessing\UsenetDownloadService;
use App\Services\Categorization\CategorizationService;
use App\Services\NNTP\NNTPService;
use App\Services\Nzb\NzbService;
use App\Services\ReleaseExtraService;
use App\Services\ReleaseImageService;
use App\Services\Yenc\YencPart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;
use Tests\Unit\AdditionalProcessing\BuildsArchiveFixtures;
use Tests\Unit\AdditionalProcessing\CreatesProcessingConfiguration;
use Tests\Unit\AdditionalProcessing\GeneratesVideoFixtures;

class RecoverPreviewsTest extends TestCase
{
    use BuildsArchiveFixtures;
    use CreatesProcessingConfiguration;
    use GeneratesVideoFixtures;

    private string $tmp;

    private NzbService $nzbs;

    private NNTPService $nntp;

    private ReleaseImageService $images;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'testing', 'database.connections.testing.database' => ':memory:']);
        DB::purge('testing');
        DB::statement('CREATE TABLE categories (id INTEGER PRIMARY KEY, root_categories_id INTEGER, status INTEGER, disablepreview INTEGER)');
        DB::statement('CREATE TABLE usenet_groups (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE releases (id INTEGER PRIMARY KEY, guid TEXT, categories_id INTEGER DEFAULT 6999,
            groups_id INTEGER DEFAULT 41, nzbstatus INTEGER DEFAULT 1, passwordstatus INTEGER DEFAULT 0,
            haspreview INTEGER DEFAULT 0, jpgstatus INTEGER DEFAULT 0, additional_pp_claimed_at TEXT,
            additional_pp_claim_token TEXT, nfostatus INTEGER DEFAULT 1, pp_timeout_count INTEGER DEFAULT 2)');
        DB::statement('INSERT INTO categories VALUES (6999,6000,1,0),(6040,6000,1,1),(6048,6000,0,0),(2030,2000,1,0)');
        DB::statement("INSERT INTO usenet_groups VALUES (41,'test')");
        DB::statement("INSERT INTO releases (id,guid) VALUES (1,'release-1')");
        $this->tmp = sys_get_temp_dir().'/recover-test-'.bin2hex(random_bytes(6)).'/';
        File::ensureDirectoryExists($this->tmp);
        $config = $this->makeConfig(['processJPGSample' => true, 'processThumbnails' => true,
            'mediaMainVideoFallback' => true, 'mediaMainVideoMinBytes' => 10000, 'mediaArchiveSlicing' => true,
            'mediaSampleMaxBytes' => 65536, 'maximumRarSegments' => 1, 'tmpUnrarPath' => $this->tmp,
            'ffprobePath' => '/usr/bin/ffprobe', 'ffmpegPath' => '/usr/bin/ffmpeg']);
        $this->app->instance(ProcessingConfiguration::class, $config);
        $this->images = new ReleaseImageService;
        $this->images->imgSavePath = $this->tmp.'preview/';
        $this->images->jpgSavePath = $this->tmp.'sample/';
        $this->app->instance(ReleaseImageService::class, $this->images);
        $this->app->instance(MediaExtractionService::class, new MediaExtractionService($config, $this->images,
            Mockery::mock(ReleaseExtraService::class), Mockery::mock(CategorizationService::class)));
        $this->app->instance(NzbService::class, $this->nzbs = Mockery::mock(NzbService::class));
        $this->nntp = Mockery::mock(NNTPService::class);
        $this->app->instance(UsenetDownloadService::class, new UsenetDownloadService($config, $this->nntp));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_dry_run_is_local_and_filters_out_claimed_pending_disabled_and_complete_rows(): void
    {
        foreach ([['haspreview' => -1], ['haspreview' => 1], ['jpgstatus' => 1], ['passwordstatus' => 1],
            ['additional_pp_claim_token' => 'worker'], ['categories_id' => 6040], ['categories_id' => 6048],
            ['categories_id' => 2030], ['nzbstatus' => 0]] as $id => $values) {
            DB::table('releases')->insert(['id' => $id + 2, 'guid' => 'other-'.$id, ...$values]);
        }
        $this->nzbs->shouldReceive('readNzbContents')->once()->with('release-1')->andReturn($this->xml(['screen.jpg' => [32000]]));
        $this->nntp->shouldNotReceive('getArticleByMessageID');
        $this->artisan('releases:recover-previews --category=6000')->expectsOutputToContain('dry-run, 1 releases')
            ->expectsOutputToContain('pictures=1')->expectsOutputToContain('bytes=0')->assertSuccessful();
        $this->artisan('releases:recover-previews --category=6000 --apply --probe')->assertExitCode(2);
        $this->artisan('releases:recover-previews --category=6000 --control --apply')->assertExitCode(2);
        $this->artisan('releases:recover-previews --category=6000 --limit=0')->assertExitCode(2);
    }

    public function test_picture_precedes_video_probe_is_ephemeral_and_apply_is_idempotent(): void
    {
        $image = $this->picture();
        $xml = $this->xml(['sample.mp4' => [30000], 'screen.jpg' => [strlen($image)]]);
        $this->nzbs->shouldReceive('readNzbContents')->twice()->andReturn($xml);
        $this->article('screen.jpg', 1, $image, 0, strlen($image), 2);
        $before = (array) DB::table('releases')->first();
        $this->artisan('releases:recover-previews --category=6999 --probe')->expectsOutputToContain('result=recoverable source=posted-picture')->assertSuccessful();
        $this->assertSame([], File::allFiles($this->tmp));
        $this->assertSame($before, (array) DB::table('releases')->first());

        Search::shouldReceive('updateRelease')->once()->with(1);
        $this->artisan('releases:recover-previews --category=6000 --apply')->expectsOutputToContain('result=saved')->assertSuccessful();
        $this->assertSame([...$before, 'jpgstatus' => 1], (array) DB::table('releases')->first());
        $this->assertTrue($this->images->imageExists($this->images->jpgSavePath, 'release-1_thumb'));
        $this->artisan('releases:recover-previews --category=6000 --apply')->expectsOutputToContain('apply, 0 releases')->assertSuccessful();
    }

    public function test_rechecks_claim_ownership_before_publishing(): void
    {
        $image = $this->picture();
        $this->nzbs->shouldReceive('readNzbContents')->once()->andReturnUsing(function () use ($image): string {
            DB::table('releases')->update(['additional_pp_claim_token' => 'worker']);

            return $this->xml(['screen.jpg' => [strlen($image)]]);
        });
        $this->article('screen.jpg', 1, $image, 0, strlen($image));
        $this->artisan('releases:recover-previews --category=6000 --apply')->expectsOutputToContain('result=changed')->assertSuccessful();
        $this->assertSame([], File::allFiles($this->tmp));
        $this->assertSame(0, DB::table('releases')->value('jpgstatus'));
    }

    public function test_probe_recovers_an_archived_mp4_frame_from_the_last_volume_without_media_writes(): void
    {
        $file = $this->tmp.'movie.mp4';
        $this->generateVideo($file, 'testsrc2', 8, ['-c:v', 'mpeg4', '-q:v', '2']);
        $video = file_get_contents($file);
        $first = $this->rarVolume('movie.mp4', substr($video, 0, 150000), strlen($video), false, true);
        $last = $this->rarVolume('movie.mp4', substr($video, 150000), strlen($video), true, false);
        $this->nzbs->shouldReceive('readNzbContents')->once()->andReturn($this->xml([
            'set.part01.rar' => [65536, strlen($first) - 65536],
            'set.part02.rar' => [65536, strlen($last) - 98304, 32768],
        ]));
        $this->article('set.part01.rar', 1, substr($first, 0, 65536), 0, strlen($first));
        $this->article('set.part01.rar', 2, substr($first, 65536), 65536, strlen($first));
        $this->article('set.part02.rar', 1, substr($last, 0, 65536), 0, strlen($last));
        $this->article('set.part02.rar', 3, substr($last, -32768), strlen($last) - 32768, strlen($last));
        $this->artisan('releases:recover-previews --category=6999 --probe')->expectsOutputToContain('source=archive-mp4-tail tail=index-restored')
            ->expectsOutputToContain('usable 1')->assertSuccessful();
        $this->assertSame(0, DB::table('releases')->value('haspreview'));
        $this->assertCount(1, File::allFiles($this->tmp));
    }

    public function test_standalone_mp4_apply_publishes_only_the_preview(): void
    {
        $file = $this->tmp.'movie.mp4';
        $this->generateVideo($file, 'testsrc2', 8, ['-c:v', 'mpeg4', '-q:v', '2']);
        $video = file_get_contents($file);
        $size = strlen($video);
        $this->nzbs->shouldReceive('readNzbContents')->once()->andReturn($this->xml(['movie.mp4' => [65536, $size - 98304, 32768]]));
        $this->article('movie.mp4', 1, substr($video, 0, 65536), 0, $size);
        $this->article('movie.mp4', 3, substr($video, -32768), $size - 32768, $size);
        Search::shouldReceive('updateRelease')->once()->with(1);
        $before = (array) DB::table('releases')->first();
        $this->artisan('releases:recover-previews --category=6999 --apply')
            ->expectsOutputToContain('result=saved source=video-mp4-tail tail=index-restored')->assertSuccessful();
        $this->assertSame([...$before, 'haspreview' => 1], (array) DB::table('releases')->first());
        $this->assertTrue($this->images->imageExists($this->images->imgSavePath, 'release-1_thumb'));
    }

    public function test_control_probe_rechecks_an_existing_release_without_publishing(): void
    {
        DB::table('releases')->update(['haspreview' => 1]);
        $picture = $this->picture();
        $this->nzbs->shouldReceive('readNzbContents')->once()->andReturn($this->xml(['screen.jpg' => [strlen($picture)]]));
        $this->article('screen.jpg', 1, $picture, 0, strlen($picture));
        $this->artisan('releases:recover-previews --category=6000 --group=41 --probe --control')
            ->expectsOutputToContain('probe, 1 releases (control)')->expectsOutputToContain('usable 1')->assertSuccessful();
        $this->assertSame(0, DB::table('releases')->value('jpgstatus'));
        $this->assertSame([], File::allFiles($this->tmp));
    }

    public function test_existing_picture_is_relinked_without_overwrite_or_network_access(): void
    {
        File::ensureDirectoryExists($this->images->jpgSavePath);
        $path = $this->images->jpgSavePath.'release-1_thumb.jpg';
        $picture = $this->picture();
        file_put_contents($path, $picture);
        $this->nzbs->shouldNotReceive('readNzbContents');
        $this->nntp->shouldNotReceive('getArticleByMessageID');
        Search::shouldReceive('updateRelease')->once()->with(1);
        $this->artisan('releases:recover-previews --category=6999 --apply')
            ->expectsOutputToContain('result=saved source=existing-jpgstatus')->assertSuccessful();
        $this->assertSame($picture, file_get_contents($path));
        $this->assertSame(1, DB::table('releases')->value('jpgstatus'));
    }

    public function test_missing_or_malformed_nzb_is_never_repaired_or_deleted(): void
    {
        $this->nzbs->shouldReceive('readNzbContents')->twice()->andReturn(false, '<bad>');
        $this->nntp->shouldNotReceive('getArticleByMessageID');
        $before = (array) DB::table('releases')->first();
        foreach (['missing-nzb', 'unreadable-nzb'] as $reason) {
            $this->artisan('releases:recover-previews --category=6999 --apply')
                ->expectsOutputToContain('result='.$reason)->assertSuccessful();
            $this->assertSame($before, (array) DB::table('releases')->first());
        }
    }

    private function picture(): string
    {
        $image = imagecreatetruecolor(640, 480);
        for ($x = 0; $x < 640; $x++) {
            imageline($image, $x, 0, $x, 479, (($x * 11) % 255) * 0x010101);
        }
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    private function article(string $name, int $number, string $data, int $offset, int $size, int $times = 1): void
    {
        $this->nntp->shouldReceive('getArticleByMessageID')->times($times)->with($name.'-'.$number, false)
            ->andReturn(['data' => $data, 'part' => new YencPart($name, $size, $number, $offset + 1, $offset + strlen($data))]);
    }

    /** @param array<string, list<int>> $files */
    private function xml(array $files): string
    {
        $xml = '<nzb>';
        foreach ($files as $name => $sizes) {
            $xml .= '<file subject="&quot;'.$name.'&quot; yEnc (1/'.count($sizes).')"><groups><group>test</group></groups><segments>';
            foreach ($sizes as $index => $bytes) {
                $number = $index + 1;
                $xml .= '<segment bytes="'.$bytes.'" number="'.$number.'">'.$name.'-'.$number.'</segment>';
            }
            $xml .= '</segments></file>';
        }

        return $xml.'</nzb>';
    }
}
