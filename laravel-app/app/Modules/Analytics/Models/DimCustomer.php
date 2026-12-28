<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class DimCustomer extends Model
{
    public $incrementing = false;

    protected $connection = 'analytics';

    protected $table = 'dim_customers';

    protected $primaryKey = 'customer_id';

    protected $fillable = [
        'customer_id', 'email_hash', 'cohort_month', 'lifetime_orders', 'lifetime_revenue',
    ];
}
