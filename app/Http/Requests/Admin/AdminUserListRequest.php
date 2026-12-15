<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class AdminUserListRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasRole('Admin');
    }

    public function deletedOnly(): bool
    {
        return $this->routeIs('admin.deleted.users.index');
    }

    protected function prepareForValidation(): void
    {
        // Old deleted-user links allowed field aliases and omitted the descending direction.
        $order = $this->input('ob');
        if ($this->deletedOnly() && is_string($order) && $order !== '') {
            $order = strtolower(trim($order));
            if (! str_ends_with($order, '_asc') && ! str_ends_with($order, '_desc')) {
                $order .= '_desc';
            }
            $this->merge(['ob' => str_replace(['created_at_', 'deleted_at_', 'rolename_'], ['createdat_', 'deletedat_', 'role_'], $order)]);
        }
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return self::listRules($this->all(), $this->deletedOnly());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    public static function listRules(array $input, bool $deletedOnly = false): array
    {
        $orders = getUserBrowseOrdering();
        if ($deletedOnly) {
            $orders = array_merge($orders, ['deletedat_desc', 'deletedat_asc']);
        }

        $rules = [
            'q' => ['nullable', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'host' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'integer', 'exists:roles,id'],
            'verified' => ['nullable', 'in:0,1'],
            'status' => ['nullable', 'string', 'in:active,unverified,disabled,deleted'],
            'per_page' => ['nullable', 'integer', 'in:25,50,100'],
            'ob' => ['nullable', 'string', 'in:'.implode(',', $orders)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
        foreach ($deletedOnly ? ['created', 'deleted'] : ['created'] as $date) {
            $rules[$date.'_from'] = ['nullable', 'date_format:Y-m-d'];
            $rules[$date.'_to'] = ['nullable', 'date_format:Y-m-d'];
            if (! empty($input[$date.'_from'])) {
                $rules[$date.'_to'][] = 'after_or_equal:'.$date.'_from';
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function filters(): array
    {
        $filters = array_filter($this->validated(), static fn ($value) => $value !== null && $value !== '');
        unset($filters['page'], $filters['ob'], $filters['per_page']);
        if ($this->deletedOnly()) {
            unset($filters['status']);
        }

        return array_map('strval', $filters);
    }

    public function orderBy(): string
    {
        return $this->validated('ob') ?? ($this->deletedOnly() ? 'deletedat_desc' : 'username_desc');
    }

    public function perPage(): int
    {
        $default = $this->deletedOnly() ? 25 : (int) config('nntmux.items_per_page');

        return (int) ($this->validated('per_page') ?? (in_array($default, [25, 50, 100], true) ? $default : 50));
    }
}
