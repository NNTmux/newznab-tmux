<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasswordSecurity extends Model
{
    use HasFactory; // @phpstan-ignore missingType.generics

    /**
     * @var array<string>
     */
    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['google2fa_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'google2fa_enable' => 'boolean',
            'google2fa_secret' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
