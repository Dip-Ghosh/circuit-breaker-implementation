<?php

namespace App\Modules\Order\Models;

use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    protected $table = 'idempotency_keys';

    protected $fillable = [
        'key',
        'user_id',
        'scope',
        'request_hash',
        'status',
        'response_code',
        'response_body',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'response_code' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}
