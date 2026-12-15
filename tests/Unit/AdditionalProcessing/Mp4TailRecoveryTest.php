<?php

declare(strict_types=1);

namespace Tests\Unit\AdditionalProcessing;

use App\Models\Release;
use App\Services\AdditionalProcessing\AdditionalWorkPlanner;
use App\Services\AdditionalProcessing\Enums\DownloadKind;
use App\Services\AdditionalProcessing\Media\ArchivedMediaSlicer;
use App\Services\AdditionalProcessing\Media\MediaArticleFetcher;
use App\Services\AdditionalProcessing\Media\Mp4TailRecovery;
use App\Services\AdditionalProcessing\State\MediaByteBudget;
use App\Services\AdditionalProcessing\State\ReleaseProcessingContext;
use App\Services\AdditionalProcessing\UsenetDownloadService;
use App\Services\Yenc\YencPart;
use dariusiii\rarinfo\ArchiveInfo;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class Mp4TailRecoveryTest extends TestCase
{
    use BuildsArchiveFixtures;
    use CreatesProcessingConfiguration;
    use GeneratesVideoFixtures;

    private string $path;

    private string $head;

    private string $tail;

    private UsenetDownloadService $downloads;

    private ReleaseProcessingContext $context;

    private ArchivedMediaSlicer $slicer;

    private Mp4TailRecovery $recovery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'mp4-head-');
        $this->head = pack('Na4a4', 12, 'ftyp', 'isom').pack('Na4', 1008, 'mdat').'opening';
        $this->tail = pack('Na4Na4', 16, 'moov', 8, 'mvhd');
        file_put_contents($this->path, $this->head);
        $this->downloads = Mockery::mock(UsenetDownloadService::class);
        $this->context = new ReleaseProcessingContext(new Release(['id' => 1]));
        $this->context->nzbContents = [['segments' => ['head', 'middle', 'end'], 'size' => 1036]];
        $this->slicer = new ArchivedMediaSlicer($this->makeConfig(['mediaArchiveSlicing' => true, 'processThumbnails' => true]));
        $this->recovery = new Mp4TailRecovery(new MediaArticleFetcher($this->downloads), $this->slicer);
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_recovers_a_decodable_frame_from_a_real_trailing_index_without_fetching_the_middle(): void
    {
        $file = $this->path.'.mp4';
        try {
            $this->generateVideo($file, 'testsrc2', 8, ['-c:v', 'mpeg4', '-q:v', '2']);
            $data = file_get_contents($file);
            $size = strlen($data);
            $head = substr($data, 0, 65536);
            $tail = substr($data, -32768);
            file_put_contents($this->path, $head);
            $this->assertStringNotContainsString('moov', $head);
            $this->assertStringContainsString('moov', $tail);
            $this->expectArticle('end', $tail, new YencPart('movie.mp4', $size, 3, $size - strlen($tail) + 1, $size));
            $this->assertTrue($this->recoverRaw(new YencPart('movie.mp4', $size, 1, 1, strlen($head))));
            $this->assertSame($size, filesize($this->path));
            exec('ffmpeg -v error -threads 1 -skip_frame nokey -f mov -i '.escapeshellarg($this->path).' -frames:v 1 -f framemd5 - 2>/dev/null', $output);
            $this->assertMatchesRegularExpression('/^0,/m', implode("\n", $output));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_index_split_across_two_articles_is_reassembled_backwards(): void
    {
        $this->expectArticle('end', substr($this->tail, 8), new YencPart('a', 1036, 3, 1029, 1036));
        $this->expectArticle('middle', substr($this->tail, 0, 8), new YencPart('a', 1036, 2, 1021, 1028));
        $this->assertTrue($this->recoverRaw(new YencPart('a', 1036, 1, 1, 27)));
        $this->assertSame($this->tail, file_get_contents($this->path, false, null, 1020));
    }

    public function test_it_does_not_fetch_for_fast_start_expired_deadlines_or_insufficient_budget(): void
    {
        $this->downloads->shouldNotReceive('downloadArticle');
        $first = new YencPart('a', 1036, 1, 1, 27);
        $this->assertFalse($this->recoverRaw($first, 1));
        $this->assertFalse($this->recoverRaw($first, 2000, 0));
        file_put_contents($this->path, substr($this->head, 0, 12).$this->tail.substr($this->head, 12));
        $this->assertFalse($this->recoverRaw($first));
    }

    public function test_missing_articles_and_provider_errors_leave_the_head_untouched(): void
    {
        $this->downloads->shouldReceive('downloadArticle')->once()->andReturn([
            'success' => false, 'data' => null, 'part' => null, 'groupUnavailable' => false,
        ]);
        $first = new YencPart('a', 1036, 1, 1, 27);
        $this->assertFalse($this->recoverRaw($first));
        $this->assertSame('tail-unavailable', $this->context->mp4TailStatus);
        $this->downloads->shouldReceive('downloadArticle')->once()->andThrow(new \RuntimeException('timeout'));
        $this->assertFalse($this->recoverRaw($first));
        $this->assertSame('tail-read-error', $this->context->mp4TailStatus);
        $this->assertSame($this->head, file_get_contents($this->path));
    }

    public function test_it_rejects_a_mismatched_article_and_an_invalid_box_length(): void
    {
        $first = new YencPart('a', 1036, 1, 1, 27);
        $this->expectArticle('end', $this->tail, new YencPart('other', 1036, 3, 1021, 1036));
        $this->assertFalse($this->recoverRaw($first));
        $this->expectArticle('end', pack('N', 17).substr($this->tail, 4), new YencPart('a', 1036, 3, 1021, 1036));
        $this->assertFalse($this->recoverRaw($first));
        $this->assertSame($this->head, file_get_contents($this->path));
    }

    public static function archiveCases(): iterable
    {
        yield 'matching final volume' => ['movie.mp4', 'movie.part02.rar', false, true];
        yield 'wrong entry' => ['other.mp4', 'movie.part02.rar', false, false];
        yield 'not last' => ['movie.mp4', 'movie.part02.rar', true, false];
        yield 'missing second volume' => ['movie.mp4', 'movie.part03.rar', false, false];
        yield 'unrelated set' => ['movie.mp4', 'other.part02.rar', false, false];
    }

    #[DataProvider('archiveCases')]
    public function test_only_the_verified_last_volume_of_the_same_set_can_supply_the_index(string $name, string $last, bool $more, bool $ok): void
    {
        $start = $this->rarVolume('movie.mp4', str_pad($this->head, 600, 'x'), 1036, false, true);
        $end = $this->rarVolume($name, str_repeat('y', 420).$this->tail, 1036, true, $more);
        $this->context->nzbContents = [
            ['title' => 'movie.part01.rar', 'segments' => ['v1'], 'size' => strlen($start)],
            ['title' => $last, 'segments' => ['v2'], 'size' => strlen($end)],
        ];
        $plan = $this->context->workPlan = (new AdditionalWorkPlanner($this->makeConfig()))->plan($this->context->nzbContents, '');
        $archive = new ArchiveInfo;
        $archive->setData($start, true);
        $this->slicer->register($this->context, $start, $archive->getArchiveFileList(), $plan->archiveCandidates[0]);
        if ($last === 'movie.part02.rar') {
            $this->expectArticle('v2', $end, new YencPart($last, strlen($end)));
        } else {
            $this->downloads->shouldNotReceive('downloadArticle');
        }
        $result = $this->recovery->recover($this->context, $this->context->archivedMedia[0], null, $this->path, new MediaByteBudget(2048), INF);
        $this->assertSame($ok, $result, $this->context->mp4TailStatus);
        if ($ok) {
            $this->assertSame($this->tail, file_get_contents($this->path, false, null, 1020));
        }
    }

    private function recoverRaw(YencPart $part, int $limit = 4194304, float $deadline = INF): bool
    {
        return $this->recovery->recover($this->context, 0, $part, $this->path, new MediaByteBudget($limit), $deadline);
    }

    private function expectArticle(string $id, string $data, YencPart $part): void
    {
        $this->downloads->shouldReceive('downloadArticle')->once()->with(DownloadKind::MediaSource, $id, '', 1)
            ->andReturn(['success' => true, 'data' => $data, 'part' => $part, 'groupUnavailable' => false]);
    }
}
