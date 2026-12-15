<?php

declare(strict_types=1);

namespace App\Http\Requests\Forum;

use Illuminate\Foundation\Http\FormRequest;

final class CategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('moderate-forum');
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'accepts_threads' => ['required', 'boolean'],
            'is_private' => ['required', 'boolean'],
            'thread_approval_enabled' => ['required', 'boolean'],
            'post_approval_enabled' => ['required', 'boolean'],
            'color_light_mode' => ['nullable', 'regex:/^#[a-fA-F0-9]{6}$/D'],
            'color_dark_mode' => ['nullable', 'regex:/^#[a-fA-F0-9]{6}$/D'],
        ];
    }
}
