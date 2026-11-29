<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Content;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminContentListRequest extends FormRequest
{
    public const VIEW_TRASH = 'trash';

    public function authorize(): bool
    {
        return $this->user()?->hasRole('Admin') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'view' => ['nullable', Rule::in([self::VIEW_TRASH])],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([Content::STATUS_ENABLED, Content::STATUS_DISABLED])],
            'role' => ['nullable', Rule::in([Content::ROLE_EVERYONE, Content::ROLE_LOGGED_IN, Content::ROLE_ADMIN])],
        ];
    }

    /**
     * Filters for Content::scopeFilter(). An empty string means "not filtered".
     *
     * @return array{search: string, status: string, role: string}
     */
    public function filters(): array
    {
        return [
            'search' => $this->scalarInput('search'),
            'status' => $this->scalarInput('status'),
            'role' => $this->scalarInput('role'),
        ];
    }

    public function showsTrash(): bool
    {
        return $this->scalarInput('view') === self::VIEW_TRASH;
    }

    private function scalarInput(string $key): string
    {
        $value = $this->input($key, '');

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
