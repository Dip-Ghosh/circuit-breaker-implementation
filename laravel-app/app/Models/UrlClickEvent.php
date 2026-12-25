<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UrlClickEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'short_code',
        'referrer',
        'ip_hash',
        'clicked_at',
    ];

    protected $casts = [
        'clicked_at' => 'datetime',
    ];
}
