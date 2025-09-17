<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::connection('mongodb')->create('password_resets', function (Blueprint $collection) {
            $collection->string('email')->index();
            $collection->string('tenant_id')->index();
            $collection->string('token');
            $collection->dateTime('last_hit_at')->nullable();
            $collection->dateTime('expire_at')->nullable();

            // TTL index (MongoDB auto deletes after expire_at)
            $collection->index('expire_at', null, null, ['expireAfterSeconds' => 0]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
          Schema::connection('mongodb')->dropIfExists('password_resets');
    }
};
