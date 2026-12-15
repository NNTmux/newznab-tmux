<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminUserSaveRequest extends FormRequest
{
    public const PREFERENCES = ['movieview' => 'Movies', 'musicview' => 'Music', 'gameview' => 'Games', 'consoleview' => 'Console', 'bookview' => 'Books'];

    public function authorize(): bool
    {
        return $this->user()?->hasRole('Admin') === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = $this->integer('id');

        return [
            'action' => ['required', 'in:submit'],
            'id' => ['nullable', 'integer', 'min:1'],
            'username' => ['required', 'string', 'max:50', Rule::unique('users')->ignore($id)],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($id)],
            'password' => [$id ? 'nullable' : 'required', 'string', 'min:8', 'max:255'],
            'role' => ['required', 'integer', 'exists:roles,id'],
            'rolechangedate' => ['nullable', 'date_format:Y-m-d\TH:i:s,Y-m-d\TH:i,Y-m-d H:i:s,Y-m-d H:i'],
            'stack_role' => ['sometimes', 'boolean'],
            'cancel_pending_role' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
            'invites' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            ...array_fill_keys(array_keys(self::PREFERENCES), ['sometimes', 'boolean']),
        ];
    }
}
