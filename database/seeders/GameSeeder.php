<?php

namespace Database\Seeders;

use App\Models\Game;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GameSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $games = [
            [
                'slug' => 'mobile-legends',
                'name' => 'Mobile Legends',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'free-fire',
                'name' => 'Free Fire',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
        ];

        DB::transaction(function () use ($games): void {
            foreach ($games as $game) {
                Game::updateOrCreate(
                    ['slug' => $game['slug']],
                    [
                        'name' => $game['name'],
                        'thumbnail' => $game['thumbnail'],
                        'requires_server_id' => $game['requires_server_id'],
                        'is_active' => $game['is_active'],
                    ]
                );
            }
        });
    }
}
