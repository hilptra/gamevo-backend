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
        $catalog = [
            'mobile-legends' => [
                [
                    'name' => '86 Diamonds',
                    'price' => 20000,
                    'base_price' => 17000,
                    'is_active' => true,
                    'sort_order' => 1,
                ],
                [
                    'name' => '172 Diamonds',
                    'price' => 38000,
                    'base_price' => 33000,
                    'is_active' => true,
                    'sort_order' => 2,
                ],
            ],
            'free-fire' => [
                [
                    'name' => '70 Diamonds',
                    'price' => 10000,
                    'base_price' => 8500,
                    'is_active' => true,
                    'sort_order' => 1,
                ],
                [
                    'name' => '140 Diamonds',
                    'price' => 20000,
                    'base_price' => 18500,
                    'is_active' => true,
                    'sort_order' => 2,
                ],
            ],
        ];

        DB::transaction(function () use ($catalog): void {
            foreach ($catalog as $gameSlug => $products) {
                $game = Game::where('slug', $gameSlug)->firstOrFail();

                foreach ($products as $product) {
                    Product::updateOrCreate(
                        [
                            'game_id' => $game->id,
                            'name' => $product['name'],
                        ],
                        [
                            'price' => $product['price'],
                            'base_price' => $product['base_price'],
                            'is_active' => $product['is_active'],
                            'sort_order' => $product['sort_order'],
                        ]
                    );
                }
            }
        });
    }
}
