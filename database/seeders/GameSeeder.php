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
            [
                'slug' => 'pubg-mobile',
                'name' => 'PUBG Mobile',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'call-of-duty-mobile',
                'name' => 'Call of Duty Mobile',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'honor-of-kings',
                'name' => 'Honor of Kings',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'arena-of-valor',
                'name' => 'Arena of Valor',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'wild-rift',
                'name' => 'League of Legends: Wild Rift',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'genshin-impact',
                'name' => 'Genshin Impact',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'honkai-star-rail',
                'name' => 'Honkai: Star Rail',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'zenless-zone-zero',
                'name' => 'Zenless Zone Zero',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'wuthering-waves',
                'name' => 'Wuthering Waves',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'ragnarok-m',
                'name' => 'Ragnarok M',
                'thumbnail' => null,
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'roblox',
                'name' => 'Roblox',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'valorant',
                'name' => 'Valorant',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'steam-wallet',
                'name' => 'Steam Wallet',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'minecraft',
                'name' => 'Minecraft',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'clash-of-clans',
                'name' => 'Clash of Clans',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'clash-royale',
                'name' => 'Clash Royale',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'brawl-stars',
                'name' => 'Brawl Stars',
                'thumbnail' => null,
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'sausage-man',
                'name' => 'Sausage Man',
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
