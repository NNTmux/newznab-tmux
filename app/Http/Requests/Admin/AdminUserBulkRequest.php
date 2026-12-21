<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdminUserBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('Admin') === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $actions = $this->routeIs('admin.deleted.users.bulk') ? 'restore,delete' : 'delete,verify,resend_verification,regenerate_api_tokens';

        return [
            'action' => ['required', 'string', 'in:'.$actions],
            'user_ids' => ['bail', 'required', 'array', 'list', 'min:1', 'max:100'],
            'user_ids.*' => ['integer', 'min:1'],
            'confirmed' => ['accepted_if:action,regenerate_api_tokens'],
            'notify_users' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Validate the whole selection in one query before acting on any account.
            $ids = $this->ids();
            if (User::withTrashed()->whereKey($ids)->count() !== count($ids)) {
                $validator->errors()->add('user_ids', 'A selected account no longer exists. Refresh the list and try again.');
            }
        }];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_unique(array_map('intval', $this->validated('user_ids'))));
    }
}
