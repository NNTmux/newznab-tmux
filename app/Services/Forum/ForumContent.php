<?php

declare(strict_types=1);

namespace App\Services\Forum;

use App\Models\Forum\Post;
use Illuminate\Support\HtmlString;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class ForumContent
{
    public const int LIMIT = 100000;

    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig)->withMaxInputLength(self::LIMIT)
            ->allowElement('a', ['href', 'title'])->allowLinkSchemes(['http', 'https'])
            ->forceAttribute('a', 'rel', 'nofollow ugc noopener noreferrer')
            ->blockElement('span')->blockElement('div');

        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre'] as $tag) {
            $config = $config->allowElement($tag);
        }
        $this->sanitizer = new HtmlSanitizer($config);
    }

    public function clean(string $html): string
    {
        return $this->sanitizer->sanitize($html);
    }

    public function render(Post $post): HtmlString
    {
        return new HtmlString($post->content_format === 'html'
            ? $this->clean($post->content)
            : nl2br(e($post->content), false));
    }
}
