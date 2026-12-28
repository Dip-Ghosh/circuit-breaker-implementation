<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class DimDate extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $connection = 'analytics';

    protected $table = 'dim_dates';

    protected $primaryKey = 'date_key';

    protected $fillable = [
        'date_key', 'full_date', 'year', 'quarter', 'month', 'month_name',
        'week_of_year', 'day_of_month', 'day_of_week', 'is_weekend',
    ];
}
