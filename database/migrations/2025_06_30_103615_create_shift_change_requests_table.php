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
       Schema::connection('mongodb')->create('shift_change_requests', function (Blueprint $collection) {
            // Indexes for fast queries
            $collection->index('user_id');
            $collection->index('tenant_id');
            $collection->index('leave_status');
            $collection->index('reason_category');
            $collection->index('start_date');
            $collection->index('end_date');
            $collection->index('details.date'); // array field

            // Common fields in your schema
            $collection->string('summary')->nullable();
            $collection->string('title')->nullable();
            $collection->integer('total_days')->nullable();
            $collection->array('approved_by')->nullable();
            $collection->array('files')->nullable();
            $collection->string('shift_start_time')->nullable();
            $collection->string('shift_end_time')->nullable();
            $collection->string('leaveTypeSubmitted')->nullable();
            $collection->integer('modified_status')->default(0);
            $collection->array('seen_by')->nullable();

            // Default timestamps & soft delete
            $collection->timestamps();
            $collection->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('mongodb')->dropIfExists('shift_change_requests');
    }
};
