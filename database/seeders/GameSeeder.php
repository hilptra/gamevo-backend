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
                'thumbnail' => '/images/games/mobile-legends.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'free-fire',
                'name' => 'Free Fire',
                'thumbnail' => '/images/games/free-fire.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'pubg-mobile',
                'name' => 'PUBG Mobile',
                'thumbnail' => '/images/games/pubg-mobile.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'call-of-duty-mobile',
                'name' => 'Call of Duty Mobile',
                'thumbnail' => '/images/games/call-of-duty-mobile.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'honor-of-kings',
                'name' => 'Honor of Kings',
                'thumbnail' => '/images/games/honor-of-kings.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'arena-of-valor',
                'name' => 'Arena of Valor',
                'thumbnail' => '/images/games/arena-of-valor.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'wild-rift',
                'name' => 'League of Legends: Wild Rift',
                'thumbnail' => '/images/games/wild-rift.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'genshin-impact',
                'name' => 'Genshin Impact',
                'thumbnail' => '/images/games/genshin-impact.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'honkai-star-rail',
                'name' => 'Honkai: Star Rail',
                'thumbnail' => '/images/games/honkai-star-rail.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'zenless-zone-zero',
                'name' => 'Zenless Zone Zero',
                'thumbnail' => '/images/games/zenless-zone-zero.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'wuthering-waves',
                'name' => 'Wuthering Waves',
                'thumbnail' => '/images/games/wuthering-waves.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'ragnarok-m',
                'name' => 'Ragnarok M',
                'thumbnail' => '/images/games/ragnarok-m.webp',
                'requires_server_id' => true,
                'is_active' => true,
            ],
            [
                'slug' => 'roblox',
                'name' => 'Roblox',
                'thumbnail' => '/images/games/roblox.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'valorant',
                'name' => 'Valorant',
                'thumbnail' => '/images/games/valorant.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'steam-wallet',
                'name' => 'Steam Wallet',
                'thumbnail' => '/images/games/steam-wallet.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'minecraft',
                'name' => 'Minecraft',
                'thumbnail' => '/images/games/minecraft.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'clash-of-clans',
                'name' => 'Clash of Clans',
                'thumbnail' => '/images/games/clash-of-clans.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'clash-royale',
                'name' => 'Clash Royale',
                'thumbnail' => '/images/games/clash-royale.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'brawl-stars',
                'name' => 'Brawl Stars',
                'thumbnail' => '/images/games/brawl-stars.webp',
                'requires_server_id' => false,
                'is_active' => true,
            ],
            [
                'slug' => 'sausage-man',
                'name' => 'Sausage Man',
                'thumbnail' => '/images/games/sausage-man.webp',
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
