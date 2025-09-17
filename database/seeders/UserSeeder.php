<?php

namespace Database\Seeders;

use app\Models\User;
use Illuminate\Support\Str;
use Illuminate\Database\Seeder;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
    //    User::create([
    //         'first_name' =>'Sayantani',
    //         'last_name' => 'Mondal',
    //         'email' => 'sayantani@klizos.com',
    //         'role_id' =>  5,
    //         'email_verified_at' => now(),
    //         'is_active' => true,
    //         'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', // password
    //         'remember_token' => Str::random(10),
    //     ]);
    //     User::create([
    //         'first_name' =>'Hritik',
    //         'last_name' => 'Singh',
    //         'email' => 'hritik@klizos.com',
    //         'role_id' =>  5,
    //         'email_verified_at' => now(),
    //         'is_active' => true,
    //         'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', // password
    //         'remember_token' => Str::random(10),
    //     ]);
    //    User::factory(10)->create();
    }
}
