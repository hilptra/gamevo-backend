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
            GameSeeder::class,
            ProductSeeder::class,
            PlatformSeeder::class,
            GenreSeeder::class,
            TagSeeder::class,
            GameMetadataSeeder::class,
        ]);
    }
}
