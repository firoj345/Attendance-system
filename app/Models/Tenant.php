<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Tenant extends Model {
    protected $connection = 'mongodb';
    protected $collection = 'tenants';
    protected $guarded = [];

    public function tenantConfig() {
        return $this->hasOne( TenantConfig::class, 'tenant_id', '_id' );
    }

    public function departments() {
        return $this->hasMany( Department::class, 'tenant_id', '_id' );
    }

    public function users() {
        return $this->hasMany( User::class, 'tenant_id', '_id' );
    }

    public function holidays() {
        return $this->hasMany( Holiday::class, 'tenant_id', '_id' );
    }
}
