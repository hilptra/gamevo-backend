<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentInFlightException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService
    ) {}

    public function store(StorePaymentRequest $request): JsonResponse
    {
        $order = Order::findOrFail($request->validated('order_id'));

        Gate::authorize('pay', $order);

        try {
            $result = $this->paymentService->createPayment($order);
        } catch (PaymentInFlightException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        } catch (PaymentGatewayException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 502);
        }

        $statusCode = $result['reused'] ? 200 : 201;

        return response()->json([
            'data' => [
                'payment' => new PaymentResource($result['payment']),
                'snap_token' => $result['snap_token'],
            ],
            'message' => $result['reused']
                ? 'Pembayaran aktif ditemukan'
                : 'Pembayaran berhasil dibuat',
        ], $statusCode);
    }
}
