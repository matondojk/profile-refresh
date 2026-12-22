<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'account_id',
        'username',
        'external_id',
        'name',
        'about',
        'avatar',
        'likes',
        'revision',
        'raw_payload',
        'last_attempted_at',
        'last_refreshed_at',
        'next_refresh_at',
        'refresh_pending',
        'last_error',
        'last_error_code',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
            'likes' => 'integer',
            'revision' => 'integer',
            'refresh_pending' => 'boolean',
            'last_attempted_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'next_refresh_at' => 'datetime',
        ];
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array{id: int|null, account_id: string|null, username: string|null, name: string|null, likes: int|null}
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'username' => $this->username,
            'name' => $this->name,
            'likes' => $this->likes,
        ];
    }

    /**
     * Calculate the next scheduled refresh timestamp based on likes count.
     */
    public static function calculateNextRefreshAt(int $likes): Carbon
    {
        return $likes > 100_000
            ? now()->addHours(24)
            : now()->addHours(72);
    }
}
