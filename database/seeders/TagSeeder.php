<?php

namespace Database\Seeders;

use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TagSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $tags = [
            ['slug' => 'popular', 'name' => 'Popular'],
            ['slug' => 'esports', 'name' => 'Esports'],
            ['slug' => 'gacha', 'name' => 'Gacha'],
            ['slug' => 'cross-platform', 'name' => 'Cross-Platform'],
            ['slug' => 'casual', 'name' => 'Casual'],
            ['slug' => 'pvp', 'name' => 'PvP'],
            ['slug' => 'co-op', 'name' => 'Co-Op'],
            ['slug' => 'digital-wallet', 'name' => 'Digital Wallet'],
            ['slug' => 'bedrock-edition', 'name' => 'Bedrock Edition'],
        ];

        DB::transaction(function () use ($tags): void {
            foreach (array_values($tags) as $index => $tag) {
                Tag::updateOrCreate(
                    ['slug' => $tag['slug']],
                    [
                        'name' => $tag['name'],
                        'sort_order' => $index + 1,
                        'is_active' => true,
                    ]
                );
            }
        });
    }
}
