<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Content;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('Admin') === true;
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['title', 'url', 'metadescription', 'metakeywords'] as $field) {
            $value = $this->input($field);
            $trimmed[$field] = is_string($value) ? trim($value) : $value;
        }

        $this->merge($trimmed);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string', 'max:2000'],
            'body' => ['nullable', 'string'],
            'metadescription' => ['nullable', 'string', 'max:1000'],
            'metakeywords' => ['nullable', 'string', 'max:1000'],
            'contenttype' => ['required', 'integer', Rule::in([Content::TYPE_USEFUL, Content::TYPE_INDEX])],
            'status' => ['required', 'integer', Rule::in([Content::STATUS_ENABLED, Content::STATUS_DISABLED])],
            'role' => ['required', 'integer', Rule::in([Content::ROLE_EVERYONE, Content::ROLE_LOGGED_IN, Content::ROLE_ADMIN])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'url' => 'URL',
            'body' => 'body content',
            'metadescription' => 'meta description',
            'metakeywords' => 'meta keywords',
            'contenttype' => 'content type',
            'role' => 'visibility',
        ];
    }

    /**
     * The validated form as column values. Every field is kept whatever the content type,
     * so switching a row's type and back loses nothing.
     *
     * @return array{title: string, url: string|null, body: string, metadescription: string, metakeywords: string, contenttype: int, status: int, role: int}
     */
    public function contentAttributes(): array
    {
        $validated = $this->validated();

        return [
            'title' => (string) ($validated['title'] ?? ''),
            'url' => $this->normaliseUrl($validated['url'] ?? null),
            'body' => (string) ($validated['body'] ?? ''),
            'metadescription' => (string) ($validated['metadescription'] ?? ''),
            'metakeywords' => (string) ($validated['metakeywords'] ?? ''),
            'contenttype' => (int) $validated['contenttype'],
            'status' => (int) $validated['status'],
            'role' => (int) $validated['role'],
        ];
    }

    /**
     * Internal paths get a leading and a trailing slash; full addresses and bare domains
     * (example.com) are stored as typed. No URL is stored as null, which the sidebar
     * prints as a text-only entry.
     */
    private function normaliseUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        $hasProtocol = str_starts_with($url, 'http://') || str_starts_with($url, 'https://');
        $isDomain = ! str_starts_with($url, '/') && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]*\.[a-zA-Z]{2,}/', $url) === 1;

        if ($hasProtocol || $isDomain) {
            return $url;
        }

        return '/'.trim($url, '/').(trim($url, '/') === '' ? '' : '/');
    }
}
