<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function validateGameAccount(string $gameAccountId, ?string $gameServerId): array
    {
        // Validasi dummy untuk MVP. Nanti bagian ini yang diganti
        // dengan pemanggilan API provider asli (mis. cek ke Digiflazz).
        return [
            'valid' => true,
            'username' => 'Player_'.substr($gameAccountId, -4),
        ];
    }

    public function createOrder(
        User $user,
        Product $product,
        string $gameAccountId,
        ?string $gameServerId,
        ?int $expectedGameId = null
    ): Order {
        if (blank($gameAccountId)) {
            throw ValidationException::withMessages([
                'game_account_id' => ['User ID game wajib diisi.'],
            ]);
        }

        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $product, $gameAccountId, $gameServerId, $expectedGameId): Order {
                    /** @var Product $lockedProduct */
                    $lockedProduct = Product::whereKey($product->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    /** @var Game|null $lockedGame */
                    $lockedGame = Game::whereKey($lockedProduct->game_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $lockedProduct->is_active) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Produk tidak tersedia atau nonaktif.'],
                        ]);
                    }

                    if (! $lockedGame || ! $lockedGame->is_active) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Game tidak tersedia atau nonaktif.'],
                        ]);
                    }

                    if ($expectedGameId !== null && $lockedProduct->game_id !== $expectedGameId) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Produk tidak sesuai dengan game yang dipilih.'],
                        ]);
                    }

                    if ($lockedGame->requires_server_id && blank($gameServerId)) {
                        throw ValidationException::withMessages([
                            'game_server_id' => ['Server ID wajib diisi untuk game ini!'],
                        ]);
                    }

                    return Order::create([
                        'order_number' => $this->generateOrderNumber(),
                        'user_id' => $user->id,
                        'product_id' => $lockedProduct->id,
                        'game_account_id' => $gameAccountId,
                        'game_server_id' => $gameServerId,
                        'product_name_snapshot' => $lockedProduct->name,
                        'price_snapshot' => $lockedProduct->price,
                        'status' => 'pending',
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        throw new \LogicException('Unreachable order creation state.');
    }

    private function generateOrderNumber(): string
    {
        return 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
    }
}
