<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            JobLevelSeeder::class,
            AreaSeeder::class,
            DivisiSeeder::class,
            UserSeeder::class,
            // DailySeeder::class,
            // WeeklySeeder::class,
            // MonthlySeeder::class,
        ]);
    }
}
