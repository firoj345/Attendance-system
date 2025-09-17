<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class PasswordReset extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'password_resets';

    protected $fillable = [
        'email',
        'tenant_id',
        'token',
        'last_hit_at',
        'expire_at',
    ];

    protected $casts = [
        'last_hit_at' => 'datetime',
        'expire_at'   => 'datetime',
    ];

    public $timestamps = false; // no created_at/updated_at
}
