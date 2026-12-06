<?php

namespace Database\Seeders;

use App\Models\JobLevel;
use Illuminate\Database\Seeder;

class JobLevelSeeder extends Seeder
{
    /**
     * Urutan baris menentukan id yang dipakai UserSeeder, jadi jangan diubah.
     * Level mengikuti grade bawaan di migrasi 2026_10_01_120000.
     */
    public function run(): void
    {
        JobLevel::insert([
            [
                'name' => 'ADMIN',
                'level' => 100,
            ],
            [
                'name' => 'STAFF',
                'level' => 10,
            ],
            [
                'name' => 'TEAM LEADER',
                'level' => 20,
            ],
            [
                'name' => 'COORDINATOR',
                'level' => 30,
            ],
            [
                'name' => 'MANAGER',
                'level' => 40,
            ],
            [
                'name' => 'CHIEF',
                'level' => 50,
            ],
            [
                'name' => 'BOD',
                'level' => 60,
            ],
        ]);
    }
}
