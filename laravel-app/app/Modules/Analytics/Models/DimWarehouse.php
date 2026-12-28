<?php

namespace App\Modules\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class DimWarehouse extends Model
{
    public $incrementing = false;

    protected $connection = 'analytics';

    protected $table = 'dim_warehouses';

    protected $primaryKey = 'warehouse_id';

    protected $fillable = ['warehouse_id', 'code', 'name', 'city'];
}
