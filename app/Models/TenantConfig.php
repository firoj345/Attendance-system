<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class TenantConfig extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'tenant_configs';
    protected $guarded = [];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', '_id');
    }
    
   
}
