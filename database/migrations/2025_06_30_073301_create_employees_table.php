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
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->unique();
            $table->string('emp_id')->nullable();
            $table->string('photo')->nullable();
            $table->string('personal_email')->nullable();
            $table->unsignedBigInteger('designation')->nullable();
            $table->unsignedBigInteger('shift')->nullable();
            $table->unsignedBigInteger('emp_type')->nullable();
            $table->timestamp('joining_date')->nullable();
            $table->string('reporter')->nullable();
            $table->timestamp('anniversary')->nullable();
            $table->timestamp('dob')->nullable();
            $table->enum('gender',['Male','Female']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
