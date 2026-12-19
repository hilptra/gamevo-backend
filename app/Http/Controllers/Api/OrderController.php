<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\OrderCancellationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\ValidateGameAccountRequest;
use App\Http\Resources\OrderResource;
use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    private const PAYMENT_LIFECYCLE_RELATION = 'payments:id,order_id,attempt_number,status,provider_status,snap_token,snap_requested_at,midtrans_transaction_id,payment_method';

    public function __construct(
        private readonly OrderService $orderService
    ) {}

    public function validateAccount(ValidateGameAccountRequest $request, Game $game): JsonResponse
    {
        if (! $game->is_active) {
            return response()->json(['message' => 'Game tidak tersedia.'], 404);
        }

        $result = $this->orderService->validateGameAccount(
            $request->validated('game_account_id'),
            $request->validated('game_server_id')
        );

        return response()->json(['data' => $result]);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $product = Product::findOrFail($validated['product_id']);

        $order = $this->orderService->createOrder(
            user: $request->user(),
            product: $product,
            gameAccountId: $validated['game_account_id'],
            gameServerId: $validated['game_server_id'] ?? null,
            expectedGameId: isset($validated['game_id']) ? (int) $validated['game_id'] : null,
        );

        $order->loadMissing([self::PAYMENT_LIFECYCLE_RELATION, 'topUpTransaction', 'product.game']);

        return response()->json([
            'data' => new OrderResource($order),
            'message' => 'Order berhasil dibuat.',
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = min(
            max((int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        $orders = $request->user()
            ->orders()
            ->with([self::PAYMENT_LIFECYCLE_RELATION, 'topUpTransaction', 'product.game'])
            ->latest()
            ->paginate($perPage);

        return OrderResource::collection($orders)->response();
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        Gate::authorize('view', $order);

        $order->loadMissing([self::PAYMENT_LIFECYCLE_RELATION, 'topUpTransaction', 'product.game']);

        return response()->json([
            'data' => new OrderResource($order),
        ]);
    }

    public function cancel(Request $request, Order $order): JsonResponse
    {
        Gate::authorize('cancel', $order);

        try {
            $result = $this->orderService->cancelOrder($order, $request->user());
        } catch (OrderCancellationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }

        $cancelledOrder = $result['order'];
        $cancelledOrder->loadMissing([self::PAYMENT_LIFECYCLE_RELATION, 'topUpTransaction', 'product.game']);

        return response()->json([
            'data' => new OrderResource($cancelledOrder),
            'message' => $result['already_cancelled']
                ? 'Pesanan ini sudah dibatalkan.'
                : 'Pesanan berhasil dibatalkan.',
        ]);
    }
}
