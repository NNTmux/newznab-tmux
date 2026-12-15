<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Forum\Post;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class UserContentTemplateEscapingTest extends TestCase
{
    #[Test]
    public function forum_messages_escape_legacy_text_and_sanitize_html_including_approval_views(): void
    {
        $post = new Post(['content' => '<strong>Example</strong><img src=x onerror=alert(1)>', 'content_format' => 'plain']);
        $render = fn () => view('forum.partials.body', ['message' => $post])->render();
        $this->assertStringContainsString('&lt;strong&gt;Example&lt;/strong&gt;', $render());
        $post->content_format = 'html';
        $this->assertStringContainsString('<strong>Example</strong>', $render());
        $this->assertStringNotContainsString('<img', $render());
        foreach (['pending', 'partials/thread', 'partials/post', 'partials/quote'] as $name) {
            $template = file_get_contents(resource_path("views/forum/{$name}.blade.php"));
            $this->assertStringContainsString('forum.partials.body', $template);
            $this->assertStringNotContainsString('{!!', $template);
        }
    }

    #[Test]
    public function forum_alerts_escape_their_message(): void
    {
        $html = Blade::render('<x-alert>{{ $message }}</x-alert>', ['message' => 'Marked <img src=x onerror=alert(1)> as read']);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    #[Test]
    public function movie_page_trailer_is_an_escaped_new_tab_link(): void
    {
        $block = $this->trailerBlock();
        $site = (object) ['dereferrerLink' => ''];

        $html = Blade::render($block, ['site' => $site, 'movie' => ['trailer_url' => 'https://www.youtube.com/watch?v=x"><script>alert(1)</script>']]);
        $withoutTrailer = Blade::render($block, ['site' => $site, 'movie' => ['trailer_url' => null]]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=x&quot;&gt;&lt;script&gt;', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringNotContainsString('Watch Trailer', $withoutTrailer);
    }

    private function trailerBlock(): string
    {
        $page = (string) file_get_contents(resource_path('views/movies/viewmoviefull.blade.php'));
        $start = strpos($page, '<!-- Trailer -->');
        $this->assertNotFalse($start);
        $end = strpos($page, '@endif', $start);
        $this->assertNotFalse($end);

        return substr($page, $start, $end - $start + \strlen('@endif'));
    }
}
