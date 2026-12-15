<?php

declare(strict_types=1);

namespace App\Http\Requests\Forum;

use App\Services\Forum\ForumContent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class MessageRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => $this->routeIs('forum.thread.store') ? ['required', 'string', 'min:3', 'max:255'] : ['exclude'],
            'post' => ['nullable', 'integer', 'min:1'],
            'content' => ['required', 'string', 'max:'.ForumContent::LIMIT],
            'format' => ['sometimes', 'in:plain,html'],
        ];
    }

    /** @return array{content:string, content_format:string} */
    public function message(): array
    {
        $format = $this->validated('format', 'plain');
        $content = $this->validated('content');
        $text = $content;
        if ($format === 'html') {
            $content = app(ForumContent::class)->clean($content);
            $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5);
        }
        if (mb_strlen(mb_trim($text)) < 3 || strlen($content) > 65535) {
            throw ValidationException::withMessages(['content' => __('Enter at least three characters and keep your formatted message under 64 KiB.')]);
        }

        return ['content' => $content, 'content_format' => $format];
    }
}
