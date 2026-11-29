<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\UserRole;
use App\Models\Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContentTest extends TestCase
{
    #[Test]
    public function it_resolves_absolute_urls_as_is(): void
    {
        $content = new Content(['url' => 'https://example.com/page']);

        $this->assertSame('https://example.com/page', $content->resolved_url);
        $this->assertTrue($content->is_external_url);
    }

    #[Test]
    public function it_resolves_http_urls_as_is(): void
    {
        $content = new Content(['url' => 'http://example.com']);

        $this->assertSame('http://example.com', $content->resolved_url);
        $this->assertTrue($content->is_external_url);
    }

    #[Test]
    public function it_prepends_https_to_bare_domains(): void
    {
        $content = new Content(['url' => 'chatgpt.ai']);

        $this->assertSame('https://chatgpt.ai', $content->resolved_url);
        $this->assertTrue($content->is_external_url);
    }

    #[Test]
    public function it_resolves_internal_paths_against_the_site_url(): void
    {
        $content = new Content(['url' => '/forum']);

        $this->assertSame(url('/forum'), $content->resolved_url);
        $this->assertFalse($content->is_external_url);
    }

    #[Test]
    public function it_returns_null_url_when_url_is_empty(): void
    {
        $content = new Content(['url' => null]);

        $this->assertNull($content->resolved_url);
        $this->assertFalse($content->is_external_url);
    }

    #[Test]
    #[DataProvider('visibilityCases')]
    public function it_decides_visibility_from_the_viewer_role(int $contentRole, int $viewerRole, bool $visible): void
    {
        $content = new Content(['role' => $contentRole]);

        $this->assertSame($visible, $content->isVisibleToRole($viewerRole));
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function visibilityCases(): array
    {
        return [
            'everyone content, guest' => [Content::ROLE_EVERYONE, Content::ROLE_EVERYONE, true],
            'logged-in content, guest' => [Content::ROLE_LOGGED_IN, Content::ROLE_EVERYONE, false],
            'logged-in content, user' => [Content::ROLE_LOGGED_IN, Content::ROLE_LOGGED_IN, true],
            'admin content, user' => [Content::ROLE_ADMIN, Content::ROLE_LOGGED_IN, false],
            'admin content, admin' => [Content::ROLE_ADMIN, UserRole::ADMIN->value, true],
            'admin content, moderator' => [Content::ROLE_ADMIN, UserRole::MODERATOR->value, true],
            'logged-in content, moderator' => [Content::ROLE_LOGGED_IN, UserRole::MODERATOR->value, true],
        ];
    }

    #[Test]
    public function it_prints_seeded_text_without_its_literal_quotes(): void
    {
        $content = new Content(['body' => '"<p>Hello &amp;amp; welcome</p>"', 'metadescription' => '""']);

        $this->assertSame('<p>Hello &amp; welcome</p>', $content->renderedBody());
        $this->assertSame('', $content->metaDescriptionText());
    }

    #[Test]
    public function it_builds_a_plain_text_excerpt_without_markup_scripts_or_styles(): void
    {
        $content = new Content(['body' => '<style>p{color:red}</style><p>Tom &amp; Jerry</p><script>alert(1)</script><p>are&nbsp;back</p>']);

        $this->assertSame('Tom & Jerry are back', $content->excerpt());
        $this->assertSame('Tom & J...', $content->excerpt(7));
    }
}
