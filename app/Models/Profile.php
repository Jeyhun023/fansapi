<?php

namespace App\Models;

use App\Data\ProfileData;
use App\Enums\RefreshOutcome;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    private const POPULAR_ABOVE_LIKES = 100_000;

    private const POPULAR_REFRESH_HOURS = 24;

    private const DEFAULT_REFRESH_HOURS = 72;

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

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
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

    /**
     * Store a validated response, unless newer data is already stored.
     *
     * The revision check is part of the UPDATE, so the database decides even
     * when several workers hold an outdated copy of this model.
     */
    public function applyRefresh(ProfileData $data): RefreshOutcome
    {
        $refreshed = [
            'last_success_at' => now(),
            'next_refresh_at' => now()->addHours(self::refreshIntervalHours($data->likes)),
        ];

        $updated = self::whereKey($this->id)
            ->where(fn (Builder $query) => $query->whereNull('revision')->orWhere('revision', '<', $data->revision))
            ->update([
                'likes' => $data->likes,
                'revision' => $data->revision,
                'data' => json_encode($data->payload, JSON_THROW_ON_ERROR),
                ...$data->details(),
                ...$refreshed,
            ]);

        if ($updated) {
            $this->refresh()->searchable();

            return RefreshOutcome::Updated;
        }

        $unchanged = self::whereKey($this->id)->where('revision', $data->revision)->update($refreshed);

        return $unchanged ? RefreshOutcome::Unchanged : RefreshOutcome::Stale;
    }

    /**
     * Only touches the failure fields. The last valid data stays as it is.
     */
    public function recordFailure(string $reason): void
    {
        $this->update([
            'last_failure_at' => now(),
            'last_failure_reason' => Str::limit($reason, 200),
        ]);
    }

    /**
     * Exactly 100,000 likes belongs to the 72-hour group.
     */
    public static function refreshIntervalHours(int $likes): int
    {
        return $likes > self::POPULAR_ABOVE_LIKES ? self::POPULAR_REFRESH_HOURS : self::DEFAULT_REFRESH_HOURS;
    }

    #[Scope]
    protected function due(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()));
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
