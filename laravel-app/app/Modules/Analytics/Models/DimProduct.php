<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class DimProduct extends Model
{
    public $incrementing = false;

    protected $connection = 'analytics';

    protected $table = 'dim_products';

    protected $primaryKey = 'product_variant_id';

    protected $fillable = [
        'product_variant_id', 'product_id', 'sku', 'product_name',
        'category_name', 'brand', 'current_price',
    ];
}
