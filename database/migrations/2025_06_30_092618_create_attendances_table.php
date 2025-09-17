<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {

        $db = DB::connection('mongodb')->getMongoDB();
         $collection = $db->selectCollection('attendances');
           $collection->createIndex(
            ['tenant_id' => 1, 'user_id' => 1, 'date' => -1],
            ['name' => 'tenant_user_date_index']
        );
        //   DB::connection('mongodb')->getMongoDB()->createCollection('attendance');
        //   DB::connection('mongodb')->getMongoDB()
        //     ->attendance
        //     ->createIndex(
        //         ['tenant_id' => 1, 'user_id' => 1, 'shift' => 1],
        //         ['name' => 'tenant_user_shift_index']
        //     );
      
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
       DB::connection('mongodb')->getMongoDB()->attendance->drop();
    }
};
