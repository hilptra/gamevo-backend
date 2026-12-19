<?php

namespace Database\Factories;

use App\Models\Game;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProductFactory extends Factory
{
    public function definition(): array
    {
        return [
            'game_id' => Game::factory(),
            'name' => fake()->randomElement(['86 Diamonds', '172 Diamonds', '240 Diamonds']),
            'price' => fake()->randomElement([10000, 20000, 38000]),
            'base_price' => fake()->randomElement([8500, 17000, 33000]),
            'is_active' => true,
            'sort_order' => 1,
        ];
    }
}