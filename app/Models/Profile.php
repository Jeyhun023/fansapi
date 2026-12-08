<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'next_refresh_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Find or add a profile. The unique username index makes this safe when
     * two processes add the same profile at once.
     */
    public static function track(string $username, string $account = 'default'): self
    {
        return self::createOrFirst(
            ['username' => strtolower($username)],
            ['account_id' => Account::createOrFirst(['name' => $account])->id],
        );
    }

    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'about' => $this->about,
        ];
    }
}
