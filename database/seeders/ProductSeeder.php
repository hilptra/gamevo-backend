<?php

namespace Database\Seeders;

use App\Models\Game;
use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // All prices are portfolio/Midtrans Sandbox simulation prices in IDR, not official publisher rates.
        $catalog = [
            'mobile-legends' => [
                ['name' => '86 Diamonds', 'price' => 20000, 'base_price' => 17000],
                ['name' => '172 Diamonds', 'price' => 38000, 'base_price' => 33000],
                ['name' => 'Weekly Diamond Pass', 'price' => 28000, 'base_price' => 25000],
                ['name' => '257 Diamonds', 'price' => 58000, 'base_price' => 51500],
                ['name' => '344 Diamonds', 'price' => 76000, 'base_price' => 68000],
                ['name' => '514 Diamonds', 'price' => 114000, 'base_price' => 102000],
                ['name' => '706 Diamonds', 'price' => 155000, 'base_price' => 139000],
                ['name' => '1412 Diamonds', 'price' => 308000, 'base_price' => 277000],
            ],
            'free-fire' => [
                ['name' => '70 Diamonds', 'price' => 10000, 'base_price' => 8500],
                ['name' => '140 Diamonds', 'price' => 20000, 'base_price' => 18500],
                ['name' => '355 Diamonds', 'price' => 48000, 'base_price' => 43000],
                ['name' => '720 Diamonds', 'price' => 96000, 'base_price' => 86500],
                ['name' => '1450 Diamonds', 'price' => 192000, 'base_price' => 173000],
                ['name' => 'Membership Mingguan', 'price' => 29000, 'base_price' => 26000],
                ['name' => 'Membership Bulanan', 'price' => 88000, 'base_price' => 79000],
            ],
            'pubg-mobile' => [
                ['name' => '60 UC', 'price' => 15000, 'base_price' => 13500],
                ['name' => '325 UC', 'price' => 74000, 'base_price' => 66500],
                ['name' => '660 UC', 'price' => 148000, 'base_price' => 133000],
                ['name' => '1800 UC', 'price' => 370000, 'base_price' => 333000],
                ['name' => '3850 UC', 'price' => 740000, 'base_price' => 666000],
                ['name' => '8100 UC', 'price' => 1480000, 'base_price' => 1332000],
            ],
            'call-of-duty-mobile' => [
                ['name' => '62 CP', 'price' => 10000, 'base_price' => 9000],
                ['name' => '128 CP', 'price' => 20000, 'base_price' => 18000],
                ['name' => '321 CP', 'price' => 49000, 'base_price' => 44000],
                ['name' => '645 CP', 'price' => 98000, 'base_price' => 88000],
                ['name' => '1373 CP', 'price' => 196000, 'base_price' => 176000],
                ['name' => '2750 CP', 'price' => 390000, 'base_price' => 351000],
            ],
            'honor-of-kings' => [
                ['name' => '80 Tokens', 'price' => 14000, 'base_price' => 12500],
                ['name' => '240 Tokens', 'price' => 42000, 'base_price' => 37500],
                ['name' => '400 Tokens', 'price' => 69000, 'base_price' => 62000],
                ['name' => '800 Tokens', 'price' => 138000, 'base_price' => 124000],
                ['name' => '1200 Tokens', 'price' => 205000, 'base_price' => 184500],
                ['name' => 'Weekly Card', 'price' => 15000, 'base_price' => 13500],
            ],
            'arena-of-valor' => [
                ['name' => '40 Vouchers', 'price' => 10000, 'base_price' => 9000],
                ['name' => '90 Vouchers', 'price' => 20000, 'base_price' => 18000],
                ['name' => '230 Vouchers', 'price' => 50000, 'base_price' => 45000],
                ['name' => '470 Vouchers', 'price' => 100000, 'base_price' => 90000],
                ['name' => '950 Vouchers', 'price' => 198000, 'base_price' => 178000],
                ['name' => '1900 Vouchers', 'price' => 395000, 'base_price' => 355000],
            ],
            'wild-rift' => [
                ['name' => '425 Wild Cores', 'price' => 52000, 'base_price' => 47000],
                ['name' => '1000 Wild Cores', 'price' => 118000, 'base_price' => 106000],
                ['name' => '1850 Wild Cores', 'price' => 215000, 'base_price' => 193500],
                ['name' => '3275 Wild Cores', 'price' => 375000, 'base_price' => 337500],
                ['name' => '4800 Wild Cores', 'price' => 540000, 'base_price' => 486000],
                ['name' => '10000 Wild Cores', 'price' => 1080000, 'base_price' => 972000],
            ],
            'genshin-impact' => [
                ['name' => '60 Genesis Crystals', 'price' => 15000, 'base_price' => 13500],
                ['name' => '300+30 Genesis Crystals', 'price' => 73000, 'base_price' => 65500],
                ['name' => '980+110 Genesis Crystals', 'price' => 225000, 'base_price' => 202500],
                ['name' => '1980+260 Genesis Crystals', 'price' => 445000, 'base_price' => 400500],
                ['name' => '3280+600 Genesis Crystals', 'price' => 735000, 'base_price' => 661500],
                ['name' => '6480+1600 Genesis Crystals', 'price' => 1460000, 'base_price' => 1314000],
                ['name' => 'Blessing of the Welkin Moon', 'price' => 72000, 'base_price' => 65000],
            ],
            'honkai-star-rail' => [
                ['name' => '60 Oneiric Shards', 'price' => 15000, 'base_price' => 13500],
                ['name' => '300+30 Oneiric Shards', 'price' => 73000, 'base_price' => 65500],
                ['name' => '980+110 Oneiric Shards', 'price' => 225000, 'base_price' => 202500],
                ['name' => '1980+260 Oneiric Shards', 'price' => 445000, 'base_price' => 400500],
                ['name' => '3280+600 Oneiric Shards', 'price' => 735000, 'base_price' => 661500],
                ['name' => '6480+1600 Oneiric Shards', 'price' => 1460000, 'base_price' => 1314000],
                ['name' => 'Express Supply Pass', 'price' => 72000, 'base_price' => 65000],
            ],
            'zenless-zone-zero' => [
                ['name' => '60 Monochrome', 'price' => 15000, 'base_price' => 13500],
                ['name' => '300+30 Monochrome', 'price' => 73000, 'base_price' => 65500],
                ['name' => '980+110 Monochrome', 'price' => 225000, 'base_price' => 202500],
                ['name' => '1980+260 Monochrome', 'price' => 445000, 'base_price' => 400500],
                ['name' => '3280+600 Monochrome', 'price' => 735000, 'base_price' => 661500],
                ['name' => '6480+1600 Monochrome', 'price' => 1460000, 'base_price' => 1314000],
                ['name' => 'Inter-Knot Membership', 'price' => 72000, 'base_price' => 65000],
            ],
            'wuthering-waves' => [
                ['name' => '60 Lunites', 'price' => 15000, 'base_price' => 13500],
                ['name' => '300 Lunites', 'price' => 73000, 'base_price' => 65500],
                ['name' => '980 Lunites', 'price' => 225000, 'base_price' => 202500],
                ['name' => '1980 Lunites', 'price' => 445000, 'base_price' => 400500],
                ['name' => '3280 Lunites', 'price' => 735000, 'base_price' => 661500],
                ['name' => '6480 Lunites', 'price' => 1460000, 'base_price' => 1314000],
                ['name' => 'Lunite Subscription', 'price' => 72000, 'base_price' => 65000],
            ],
            'ragnarok-m' => [
                ['name' => '30 Diamonds', 'price' => 75000, 'base_price' => 67500],
                ['name' => '60 Diamonds', 'price' => 149000, 'base_price' => 134000],
                ['name' => '120 Diamonds', 'price' => 295000, 'base_price' => 265500],
                ['name' => '298 Diamonds', 'price' => 735000, 'base_price' => 661500],
                ['name' => '598 Diamonds', 'price' => 1460000, 'base_price' => 1314000],
            ],
            'roblox' => [
                ['name' => '80 Robux', 'price' => 15000, 'base_price' => 13500],
                ['name' => '400 Robux', 'price' => 75000, 'base_price' => 67500],
                ['name' => '800 Robux', 'price' => 149000, 'base_price' => 134000],
                ['name' => '1700 Robux', 'price' => 299000, 'base_price' => 269000],
                ['name' => '4500 Robux', 'price' => 749000, 'base_price' => 674000],
                ['name' => '10000 Robux', 'price' => 1490000, 'base_price' => 1341000],
            ],
            'valorant' => [
                ['name' => '475 VP', 'price' => 54000, 'base_price' => 48500],
                ['name' => '1000 VP', 'price' => 108000, 'base_price' => 97000],
                ['name' => '2050 VP', 'price' => 216000, 'base_price' => 194500],
                ['name' => '3650 VP', 'price' => 378000, 'base_price' => 340000],
                ['name' => '5350 VP', 'price' => 540000, 'base_price' => 486000],
                ['name' => '11000 VP', 'price' => 1075000, 'base_price' => 967500],
            ],
            'steam-wallet' => [
                ['name' => 'Steam Wallet Rp12.000', 'price' => 14500, 'base_price' => 13000],
                ['name' => 'Steam Wallet Rp45.000', 'price' => 51000, 'base_price' => 46500],
                ['name' => 'Steam Wallet Rp60.000', 'price' => 68000, 'base_price' => 62000],
                ['name' => 'Steam Wallet Rp90.000', 'price' => 101000, 'base_price' => 92000],
                ['name' => 'Steam Wallet Rp120.000', 'price' => 134000, 'base_price' => 122500],
                ['name' => 'Steam Wallet Rp250.000', 'price' => 278000, 'base_price' => 254000],
                ['name' => 'Steam Wallet Rp400.000', 'price' => 442000, 'base_price' => 405000],
                ['name' => 'Steam Wallet Rp600.000', 'price' => 660000, 'base_price' => 606000],
            ],
            'minecraft' => [
                ['name' => '320 Minecoins', 'price' => 30000, 'base_price' => 27000],
                ['name' => '1020 Minecoins', 'price' => 89000, 'base_price' => 80000],
                ['name' => '1720 Minecoins', 'price' => 148000, 'base_price' => 133000],
                ['name' => '3500 Minecoins', 'price' => 295000, 'base_price' => 265500],
                ['name' => '8800 Minecoins', 'price' => 725000, 'base_price' => 652500],
            ],
            'clash-of-clans' => [
                ['name' => '80 Gems', 'price' => 16000, 'base_price' => 14500],
                ['name' => '500 Gems', 'price' => 78000, 'base_price' => 70000],
                ['name' => '1200 Gems', 'price' => 155000, 'base_price' => 139500],
                ['name' => '2500 Gems', 'price' => 309000, 'base_price' => 278000],
                ['name' => '6500 Gems', 'price' => 769000, 'base_price' => 692000],
                ['name' => '14000 Gems', 'price' => 1540000, 'base_price' => 1386000],
                ['name' => 'Gold Pass', 'price' => 108000, 'base_price' => 97000],
            ],
            'clash-royale' => [
                ['name' => '80 Gems', 'price' => 16000, 'base_price' => 14500],
                ['name' => '500 Gems', 'price' => 78000, 'base_price' => 70000],
                ['name' => '1200 Gems', 'price' => 155000, 'base_price' => 139500],
                ['name' => '2500 Gems', 'price' => 309000, 'base_price' => 278000],
                ['name' => '6500 Gems', 'price' => 769000, 'base_price' => 692000],
                ['name' => '14000 Gems', 'price' => 1540000, 'base_price' => 1386000],
                ['name' => 'Pass Royale', 'price' => 108000, 'base_price' => 97000],
            ],
            'brawl-stars' => [
                ['name' => '30 Gems', 'price' => 30000, 'base_price' => 27000],
                ['name' => '80 Gems', 'price' => 78000, 'base_price' => 70000],
                ['name' => '170 Gems', 'price' => 155000, 'base_price' => 139500],
                ['name' => '360 Gems', 'price' => 309000, 'base_price' => 278000],
                ['name' => '950 Gems', 'price' => 769000, 'base_price' => 692000],
                ['name' => '2000 Gems', 'price' => 1540000, 'base_price' => 1386000],
                ['name' => 'Brawl Pass', 'price' => 108000, 'base_price' => 97000],
            ],
            'sausage-man' => [
                ['name' => '60 Candy', 'price' => 15000, 'base_price' => 13500],
                ['name' => '180 Candy', 'price' => 45000, 'base_price' => 40500],
                ['name' => '316 Candy', 'price' => 75000, 'base_price' => 67500],
                ['name' => '718 Candy', 'price' => 149000, 'base_price' => 134000],
                ['name' => '1368 Candy', 'price' => 299000, 'base_price' => 269000],
                ['name' => '3548 Candy', 'price' => 749000, 'base_price' => 674000],
            ],
        ];

        DB::transaction(function () use ($catalog): void {
            foreach ($catalog as $gameSlug => $products) {
                $game = Game::where('slug', $gameSlug)->firstOrFail();

                foreach (array_values($products) as $index => $product) {
                    Product::updateOrCreate(
                        [
                            'game_id' => $game->id,
                            'name' => $product['name'],
                        ],
                        [
                            'price' => $product['price'],
                            'base_price' => $product['base_price'],
                            'is_active' => true,
                            'sort_order' => $index + 1,
                        ]
                    );
                }
            }
        });
    }
}
