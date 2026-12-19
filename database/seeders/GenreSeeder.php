<?php

namespace Database\Seeders;

use App\Models\Genre;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GenreSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $genres = [
            ['slug' => 'moba', 'name' => 'MOBA'],
            ['slug' => 'battle-royale', 'name' => 'Battle Royale'],
            ['slug' => 'shooter', 'name' => 'Shooter'],
            ['slug' => 'action-rpg', 'name' => 'Action RPG'],
            ['slug' => 'open-world', 'name' => 'Open World'],
            ['slug' => 'rpg', 'name' => 'RPG'],
            ['slug' => 'turn-based', 'name' => 'Turn-Based'],
            ['slug' => 'mmorpg', 'name' => 'MMORPG'],
            ['slug' => 'sandbox', 'name' => 'Sandbox'],
            ['slug' => 'simulation', 'name' => 'Simulation'],
            ['slug' => 'tactical-fps', 'name' => 'Tactical FPS'],
            ['slug' => 'strategy', 'name' => 'Strategy'],
            ['slug' => 'card-battle', 'name' => 'Card Battle'],
            ['slug' => 'action', 'name' => 'Action'],
            ['slug' => 'survival', 'name' => 'Survival'],
        ];

        DB::transaction(function () use ($genres): void {
            foreach (array_values($genres) as $index => $genre) {
                Genre::updateOrCreate(
                    ['slug' => $genre['slug']],
                    [
                        'name' => $genre['name'],
                        'sort_order' => $index + 1,
                        'is_active' => true,
                    ]
                );
            }
        });
    }
}
