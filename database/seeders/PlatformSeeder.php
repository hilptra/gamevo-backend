<?php

namespace Database\Seeders;

use App\Models\Platform;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PlatformSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $platforms = [
            ['slug' => 'mobile', 'name' => 'Mobile'],
            ['slug' => 'pc', 'name' => 'PC'],
            ['slug' => 'console', 'name' => 'Console'],
        ];

        DB::transaction(function () use ($platforms): void {
            foreach (array_values($platforms) as $index => $platform) {
                Platform::updateOrCreate(
                    ['slug' => $platform['slug']],
                    [
                        'name' => $platform['name'],
                        'sort_order' => $index + 1,
                        'is_active' => true,
                    ]
                );
            }
        });
    }
}
