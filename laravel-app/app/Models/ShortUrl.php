<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShortUrl extends Model
{
    protected $primaryKey = 'short_code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'short_code',
        'long_url',
        'user_id',
        'is_custom',
        'is_blocked',
        'expires_at',
    ];

    protected $casts = [
        'is_custom' => 'boolean',
        'is_blocked' => 'boolean',
        'expires_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
