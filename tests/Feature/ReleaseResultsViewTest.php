<?php

namespace Tests\Feature;

use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\Blade;
use PDO;
use Tests\TestCase;

class ReleaseResultsViewTest extends TestCase
{
    private string $databasePath;

    public function createApplication(): Application
    {
        $this->databasePath = tempnam(sys_get_temp_dir(), 'release-views-');
        $pdo = new PDO('sqlite:'.$this->databasePath);

        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $this->databasePath,
                'cache.default' => 'array',
                'session.driver' => 'array',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }
    }

    public function test_desktop_and_mobile_preserve_release_tools_and_escape_names(): void
    {
        $user = User::factory()->make();
        $user->setRelation('roles', collect());
        $this->actingAs($user);
        $result = (object) [
            'id' => 17,
            'guid' => str_repeat('a', 32),
            'searchname' => '<script>alert("release")</script>.1080p.WEB-DL',
            'size_formatted' => '2.50 GB',
            'totalpart' => 12,
            'haspreview' => 1,
            'jpgstatus' => 1,
            'nfostatus' => 1,
            'reid' => 9,
            'total_report_count' => 2,
            'report_response_count' => 1,
            'all_report_reasons' => 'Missing files',
            'failed_count' => 3,
            'imdbid' => '1234567',
        ];

        $html = Blade::render('<x-release-results :results="$results" />', ['results' => collect([$result])]);
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Releases</title></head><body>'.$html.'</body></html>');
        $this->assertStringNotContainsString('<script>', $html);

        foreach (['.release-result-row', '.release-result-card'] as $selector) {
            $view = $document->querySelector($selector);
            $actions = $view->querySelector('.release-row-actions');
            $this->assertSame('group', $actions->getAttribute('role'));
            $this->assertSame('Release actions', $actions->getAttribute('aria-label'));
            foreach ($actions->querySelectorAll('a, button') as $action) {
                $this->assertNotEmpty($action->getAttribute('title'));
            }
            $this->assertSame('Select '.$result->searchname, $view->querySelector('.chkRelease')->getAttribute('aria-label'));
            $this->assertStringEndsWith('/getnzb/'.$result->guid, $view->querySelector('.download-nzb')->getAttribute('href'));
            $this->assertSame('button', $view->querySelector('.add-to-cart')->getAttribute('type'));
            $this->assertSame($result->guid, $view->querySelector('.add-to-cart')->getAttribute('data-guid'));
            $this->assertSame('17', $view->querySelector('.report-trigger')->getAttribute('data-report-release-id'));
            $this->assertSame(1, $view->querySelectorAll('a[title="Add to Watchlist"]')->length);
            $tools = $view->querySelector('.release-inspection-actions');
            $this->assertSame('group', $tools->getAttribute('role'));
            $this->assertSame('Release tools', $tools->getAttribute('aria-label'));
            foreach (['nfo-badge', 'preview-badge', 'sample-badge'] as $badge) {
                $tool = $tools->querySelector('.'.$badge);
                $this->assertSame($result->guid, $tool->getAttribute('data-guid'));
                $this->assertSame('button', $tool->getAttribute('type'));
            }
            $this->assertSame($result->searchname, $tools->getAttribute('data-viewer-release'));
            $this->assertSame(4, $tools->querySelectorAll('[data-viewer-tool][aria-haspopup="dialog"]')->length);
            foreach (['nfo', 'preview', 'sample', 'media'] as $type) {
                $this->assertNotNull($tools->querySelector('[data-viewer-tool="'.$type.'"]'));
            }
            $this->assertSame('17', $view->querySelector('.mediainfo-badge')->getAttribute('data-release-id'));
            $this->assertStringContainsString('Reported (2)', $view->textContent);
            $this->assertStringContainsString('Response', $view->textContent);
            $this->assertStringContainsString('Failed (3)', $view->textContent);
            $this->assertStringContainsString('2.50 GB', $view->textContent);
        }
    }

    public function test_desktop_and_mobile_share_each_thumbnail_and_skip_missing_covers(): void
    {
        request()->query->set('thumbs', '1');
        $results = collect([
            (object) ['id' => 1, 'guid' => 'first', 'searchname' => 'First', 'cover' => '/covers/first.webp'],
            (object) ['id' => 2, 'guid' => 'missing', 'searchname' => 'Missing'],
            (object) ['id' => 3, 'guid' => 'last', 'searchname' => 'Last', 'cover' => '/covers/last.jpg'],
        ]);
        $html = Blade::render('<x-release-results :results="$results" :show-thumbs="true" />', compact('results'));
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Releases</title></head><body>'.$html.'</body></html>');

        foreach (['.release-result-row', '.release-result-card'] as $selector) {
            $images = $document->querySelectorAll($selector.' img[alt="Cover"]');
            $this->assertSame(2, $images->length);
            $this->assertSame('/covers/first.webp', $images->item(0)->getAttribute('src'));
            $this->assertSame('/covers/last.jpg', $images->item(1)->getAttribute('src'));
        }
    }

    public function test_sparse_releases_omit_unavailable_tools_and_guest_report_controls(): void
    {
        $result = (object) ['id' => 18, 'guid' => str_repeat('b', 32), 'searchname' => 'Minimal release'];
        $html = Blade::render('<x-release-results :results="$results" />', ['results' => collect([$result])]);
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Releases</title></head><body>'.$html.'</body></html>');

        $this->assertSame(2, $document->querySelectorAll('.download-nzb')->length);
        $this->assertSame(0, $document->querySelectorAll('[data-viewer-tool]')->length);
        $this->assertSame(0, $document->querySelectorAll('.report-trigger, .nfo-badge, .preview-badge, .sample-badge, .mediainfo-badge')->length);
        $this->assertSame(0, $document->querySelectorAll('a[title="Add to Watchlist"]')->length);
        $this->assertStringContainsString('Unknown', $html);
        $this->assertStringContainsString('0.00 GB', $html);
    }

    public function test_detail_header_keeps_download_and_inspection_links_for_long_names(): void
    {
        $release = (object) [
            'id' => 19,
            'guid' => str_repeat('c', 32),
            'searchname' => str_repeat('Long.Release.Name.', 20),
            'nfostatus' => 1,
            'totalpart' => 12,
        ];
        $html = view('details.partials.cover-actions', [
            'release' => $release,
            'reAudio' => [['audioformat' => 'AAC']],
        ])->render();
        $document = HTMLDocument::createFromString('<!doctype html><html><head><title>Release</title></head><body>'.$html.'</body></html>');

        // The long name is the page heading (compact, wrapping header), not repeated next to the actions.
        $this->assertNull($document->querySelector('h2'));
        $this->assertStringContainsString(':compact-title="true"', (string) file_get_contents(resource_path('views/details/index.blade.php')));
        $actions = $document->querySelector('.release-detail-actions');
        $this->assertSame('group', $actions->getAttribute('role'));
        $this->assertSame('Release actions', $actions->getAttribute('aria-label'));
        $this->assertSame('19', $actions->querySelector('[data-viewer-tool="media"]')->getAttribute('data-release-id'));
        $this->assertSame('nfo', $actions->querySelector('.nfo-badge')->getAttribute('data-viewer-tool'));
        $this->assertStringEndsWith('/getnzb/'.$release->guid, $document->querySelector('.download-nzb')->getAttribute('href'));
        foreach (['nfo-badge', 'filelist-badge', 'add-to-cart'] as $action) {
            $button = $actions->querySelector('.'.$action);
            $this->assertSame($release->guid, $button->getAttribute('data-guid'));
            $this->assertSame('button', $button->getAttribute('type'));
        }
        $this->assertSame(0, $document->querySelectorAll('.report-trigger')->length);
    }

    public function test_release_pages_render_one_shared_viewer_with_text_only_metadata(): void
    {
        $html = view('partials.release-modals')->render();
        $this->assertSame(1, substr_count($html, 'x-data="releaseViewer"'));
        $this->assertStringContainsString('x-text="nfo"', $html);
        $this->assertStringContainsString('x-text="field.value"', $html);
        $this->assertStringContainsString('x-text="language"', $html);
        $this->assertStringContainsString('aria-label="Close viewer"', $html);
        $this->assertStringContainsString('aria-label="Zoom in"', $html);
    }
}
