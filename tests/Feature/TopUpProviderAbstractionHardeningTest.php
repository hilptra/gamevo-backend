<?php

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Exceptions\TopUp\TopUpInquiryException;
use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Exceptions\TopUp\TopUpProviderRejectedException;
use App\Exceptions\TopUp\TopUpUncertainOutcomeException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\TopUp\MockTopUpProvider;
use App\Services\TopUp\ProvidesTopUpIdentity;
use App\Services\TopUp\SupportsTopUpStatusInquiry;
use App\Services\TopUp\TopUpProviderInterface;
use App\Services\TopUp\TopUpRecoveryService;
use App\Services\TopUp\TopUpStatusInquiryResult;

function createHardeningFixture(
    string $orderNumber = 'ORD-HARDEN-001',
    string $orderStatus = 'paid',
    ?PaymentStatus $paymentStatus = PaymentStatus::PAID,
): array {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 38000]);

    $order = Order::create([
        'order_number' => $orderNumber,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 38000,
        'status' => $orderStatus,
    ]);

    $payment = null;
    if ($paymentStatus !== null) {
        $payment = Payment::create([
            'order_id' => $order->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $orderNumber,
            'amount' => 38000,
            'status' => $paymentStatus,
            'provider_status' => $paymentStatus === PaymentStatus::PAID ? 'settlement' : $paymentStatus->value,
            'paid_at' => $paymentStatus === PaymentStatus::PAID ? now()->subMinutes(5) : null,
        ]);
    }

    return [$order, $payment];
}

it('validates TopUpStatusInquiryResult safely and never treats empty or invalid responses as success', function () {
    $empty = TopUpStatusInquiryResult::fromArray([]);
    expect($empty->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($empty->isUnknown())->toBeTrue()
        ->and($empty->isSuccess())->toBeFalse()
        ->and($empty->isDefinitiveFailure())->toBeFalse();

    $nonDefinitiveFailure = TopUpStatusInquiryResult::fromArray([
        'status' => 'failed',
        'definitive' => false,
    ]);
    expect($nonDefinitiveFailure->isDefinitiveFailure())->toBeFalse()
        ->and($nonDefinitiveFailure->isUnknown())->toBeTrue();

    $garbage = TopUpStatusInquiryResult::fromArray([
        'status' => 'unexpected_value',
    ]);
    expect($garbage->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($garbage->isSuccess())->toBeFalse();
});

it('resolves status inquiry success, failed, pending, and unknown without resubmitting process()', function (
    string $inquiryStatus,
    bool $definitive,
    string $expectedOutcome,
    bool $expectedAccepted,
    string $expectedOrderStatus,
    string $expectedTxStatus,
    bool $expectedReconciliationRequired,
) {
    [$order] = createHardeningFixture('ORD-INQ-'.strtoupper($inquiryStatus).'-'.($definitive ? 'DEF' : 'NONDEF'), 'processing');

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $provider = new class($inquiryStatus, $definitive) implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
    {
        public function __construct(
            private readonly string $inquiryStatus,
            private readonly bool $definitive,
        ) {}

        public function providerName(): string
        {
            return 'test_provider';
        }

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            throw new RuntimeException('process() must not be called during status inquiry.');
        }

        public function inquireStatus(
            string $idempotencyKey,
            ?string $providerReferenceId = null,
            ?Order $order = null,
        ): TopUpStatusInquiryResult {
            return new TopUpStatusInquiryResult(
                status: $this->inquiryStatus,
                providerReferenceId: 'REF-INQ-123',
                definitive: $this->definitive,
                responsePayload: ['inquiry_status' => $this->inquiryStatus],
            );
        }
    };

    app()->instance(TopUpProviderInterface::class, $provider);

    $result = app(TopUpRecoveryService::class)->inquireAndReconcile($order->order_number);

    expect($result['outcome'])->toBe($expectedOutcome)
        ->and($result['accepted'])->toBe($expectedAccepted)
        ->and($result['final_order_status'])->toBe($expectedOrderStatus)
        ->and($result['final_top_up_status'])->toBe($expectedTxStatus)
        ->and($result['reconciliation_required'])->toBe($expectedReconciliationRequired);

    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();
    expect($tx->attempt_count)->toBe(1);
})->with([
    'inquiry success' => ['success', true, 'reconciled_success', true, 'success', 'success', false],
    'inquiry definitive failed' => ['failed', true, 'reconciled_failed', true, 'failed', 'failed', false],
    'inquiry non-definitive failed stays reconciling' => ['failed', false, 'inquiry_unknown', false, 'processing', 'reconciling', true],
    'inquiry pending' => ['pending', false, 'inquiry_pending', false, 'processing', 'reconciling', true],
    'inquiry unknown' => ['unknown', false, 'inquiry_unknown', false, 'processing', 'reconciling', true],
]);

it('preserves reconciling state on inquiry timeout without marking transaction failed', function () {
    [$order] = createHardeningFixture('ORD-INQ-TIMEOUT-001', 'processing');

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $provider = new class implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
    {
        public function providerName(): string
        {
            return 'test_provider';
        }

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            throw new RuntimeException('process() must not be called.');
        }

        public function inquireStatus(
            string $idempotencyKey,
            ?string $providerReferenceId = null,
            ?Order $order = null,
        ): TopUpStatusInquiryResult {
            throw new TopUpInquiryException('Gateway inquiry timed out.', 'TIMEOUT');
        }
    };

    app()->instance(TopUpProviderInterface::class, $provider);

    $result = app(TopUpRecoveryService::class)->inquireAndReconcile($order->order_number);

    expect($result['outcome'])->toBe('inquiry_failed')
        ->and($result['accepted'])->toBeFalse()
        ->and($result['final_order_status'])->toBe('processing')
        ->and($result['final_top_up_status'])->toBe('reconciling')
        ->and($result['reconciliation_required'])->toBeTrue();
});

it('handles definitive pre-submission exception safely and allows recovery retry', function () {
    [$order] = createHardeningFixture('ORD-PRESUBMIT-001', 'paid');

    $failingProvider = new class implements TopUpProviderInterface
    {
        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            throw new TopUpPreSubmissionException('Mapping SKU lokal tidak valid.', 'INVALID_MAPPING');
        }
    };

    app()->instance(TopUpProviderInterface::class, $failingProvider);
    (new ProcessTopUp($order))->handle($failingProvider);

    $order->refresh();
    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();

    expect($order->status)->toBe('failed')
        ->and($tx->status)->toBe('failed')
        ->and($tx->submitted_at)->toBeNull()
        ->and($tx->reconciliation_required)->toBeFalse()
        ->and($tx->response_payload['failure_type'] ?? null)->toBe('pre_submission');

    config(['services.topup.provider' => 'mock', 'services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_SUCCESS]);
    app()->forgetInstance(TopUpProviderInterface::class);

    $recovery = app(TopUpRecoveryService::class)->recover($order->order_number);
    expect($recovery['accepted'])->toBeTrue()
        ->and($recovery['outcome'])->toBe('recovered')
        ->and($recovery['final_order_status'])->toBe('success');
});

it('handles definitive provider rejection safely and blocks uncertain transport exception from duplicate submission', function () {
    [$rejectedOrder] = createHardeningFixture('ORD-REJECTED-001', 'paid');

    $rejectedProvider = new class implements TopUpProviderInterface
    {
        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            throw new TopUpProviderRejectedException('Akun tujuan diblokir oleh provider.', 'ACCOUNT_BLOCKED');
        }
    };

    (new ProcessTopUp($rejectedOrder))->handle($rejectedProvider);

    $rejectedOrder->refresh();
    $rejectedTx = TopUpTransaction::where('order_id', $rejectedOrder->id)->firstOrFail();

    expect($rejectedOrder->status)->toBe('failed')
        ->and($rejectedTx->status)->toBe('failed')
        ->and($rejectedTx->reconciliation_required)->toBeFalse()
        ->and($rejectedTx->response_payload['definitive_rejection'] ?? false)->toBeTrue();

    [$uncertainOrder] = createHardeningFixture('ORD-UNCERTAIN-001', 'paid');

    $uncertainProvider = new class implements TopUpProviderInterface
    {
        public int $calls = 0;

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            $this->calls++;
            throw new TopUpUncertainOutcomeException('Connection reset after request write.', 'CONN_RESET');
        }
    };

    app()->instance(TopUpProviderInterface::class, $uncertainProvider);
    (new ProcessTopUp($uncertainOrder))->handle($uncertainProvider);
    (new ProcessTopUp($uncertainOrder->fresh()))->handle($uncertainProvider);
    $recovery = app(TopUpRecoveryService::class)->recover($uncertainOrder->order_number);

    $uncertainOrder->refresh();
    $uncertainTx = TopUpTransaction::where('order_id', $uncertainOrder->id)->firstOrFail();

    expect($uncertainProvider->calls)->toBe(1)
        ->and($uncertainOrder->status)->toBe('processing')
        ->and($uncertainTx->status)->toBe('reconciling')
        ->and($uncertainTx->reconciliation_required)->toBeTrue()
        ->and($recovery['accepted'])->toBeFalse()
        ->and($recovery['outcome'])->toBe('reconciliation_required');
});

it('rejects status inquiry when payment is unpaid and preserves reconciliation_required on refunded race', function () {
    [$unpaidOrder] = createHardeningFixture('ORD-INQ-UNPAID-001', 'pending', PaymentStatus::PENDING);

    TopUpTransaction::create([
        'order_id' => $unpaidOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$unpaidOrder->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'reconciliation_required' => true,
    ]);

    config(['services.topup.provider' => 'mock', 'services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_SUCCESS]);
    $unpaidResult = app(TopUpRecoveryService::class)->inquireAndReconcile($unpaidOrder->order_number);

    expect($unpaidResult['accepted'])->toBeFalse()
        ->and($unpaidResult['outcome'])->toBe('payment_not_paid');

    [$refundedOrder] = createHardeningFixture('ORD-INQ-REFUNDED-001', 'processing', PaymentStatus::REFUNDED);

    TopUpTransaction::create([
        'order_id' => $refundedOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$refundedOrder->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $refundedResult = app(TopUpRecoveryService::class)->inquireAndReconcile($refundedOrder->order_number);

    expect($refundedResult['outcome'])->toBe('reconciled_success')
        ->and($refundedResult['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($refundedResult['reconciliation_required'])->toBeTrue();
});

it('rejects MockTopUpProvider inquireStatus in production environment', function () {
    $originalEnv = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    config(['app.env' => 'production']);

    try {
        expect(fn () => (new MockTopUpProvider)->inquireStatus('TOPUP-PROD-001'))
            ->toThrow(InvalidTopUpProviderException::class);
    } finally {
        app()->detectEnvironment(fn () => $originalEnv);
        config(['app.env' => 'testing']);
    }
});

it('does not overwrite concurrent success during inquiry regardless of stale inquiry outcome or timeout', function (string $staleBehavior) {
    [$order] = createHardeningFixture('ORD-CONC-SUCC-'.strtoupper($staleBehavior), 'processing');

    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'test_provider',
        'provider_reference_id' => 'REF-CONC-100',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $provider = new class($order->id, $tx->id, $staleBehavior) implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
    {
        public int $processCalls = 0;

        public int $inquireCalls = 0;

        public function __construct(
            private readonly int $orderId,
            private readonly int $txId,
            private readonly string $staleBehavior,
        ) {}

        public function providerName(): string
        {
            return 'test_provider';
        }

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            $this->processCalls++;

            return ['status' => 'success'];
        }

        public function inquireStatus(
            string $idempotencyKey,
            ?string $providerReferenceId = null,
            ?Order $order = null,
        ): TopUpStatusInquiryResult {
            $this->inquireCalls++;

            // Simulate another worker finalizing the transaction to success mid-inquiry.
            TopUpTransaction::whereKey($this->txId)->update([
                'status' => 'success',
                'reconciliation_required' => false,
            ]);
            Order::whereKey($this->orderId)->update(['status' => 'success']);

            if ($this->staleBehavior === 'timeout') {
                throw new TopUpInquiryException('Late inquiry timeout', 'TIMEOUT');
            }

            return new TopUpStatusInquiryResult(
                status: $this->staleBehavior,
                providerReferenceId: 'REF-CONC-100',
                definitive: false,
            );
        }
    };

    app()->instance(TopUpProviderInterface::class, $provider);

    $result = app(TopUpRecoveryService::class)->inquireAndReconcile($order->order_number);

    $order->refresh();
    $tx->refresh();

    expect($provider->processCalls)->toBe(0)
        ->and($provider->inquireCalls)->toBe(1)
        ->and($result['outcome'])->toBe('already_succeeded')
        ->and($result['accepted'])->toBeFalse()
        ->and($order->status)->toBe('success')
        ->and($tx->status)->toBe('success')
        ->and($tx->reconciliation_required)->toBeFalse();
})->with(['pending', 'unknown', 'timeout']);

it('does not revert concurrent definitive failed back to reconciling or overwrite it with success', function (string $staleBehavior) {
    [$order] = createHardeningFixture('ORD-CONC-FAIL-'.strtoupper($staleBehavior), 'processing');

    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'test_provider',
        'provider_reference_id' => 'REF-CONC-200',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $provider = new class($order->id, $tx->id, $staleBehavior) implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
    {
        public int $processCalls = 0;

        public int $inquireCalls = 0;

        public function __construct(
            private readonly int $orderId,
            private readonly int $txId,
            private readonly string $staleBehavior,
        ) {}

        public function providerName(): string
        {
            return 'test_provider';
        }

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            $this->processCalls++;

            return ['status' => 'failed'];
        }

        public function inquireStatus(
            string $idempotencyKey,
            ?string $providerReferenceId = null,
            ?Order $order = null,
        ): TopUpStatusInquiryResult {
            $this->inquireCalls++;

            // Simulate another process finalizing the transaction as failed mid-inquiry.
            TopUpTransaction::whereKey($this->txId)->update([
                'status' => 'failed',
                'reconciliation_required' => false,
                'response_payload' => ['definitive_rejection' => true],
            ]);
            Order::whereKey($this->orderId)->update(['status' => 'failed']);

            if ($this->staleBehavior === 'timeout') {
                throw new TopUpInquiryException('Late inquiry timeout', 'TIMEOUT');
            }

            return new TopUpStatusInquiryResult(
                status: $this->staleBehavior,
                providerReferenceId: 'REF-CONC-200',
                definitive: $this->staleBehavior === 'success',
            );
        }
    };

    app()->instance(TopUpProviderInterface::class, $provider);

    $result = app(TopUpRecoveryService::class)->inquireAndReconcile($order->order_number);

    $order->refresh();
    $tx->refresh();

    expect($provider->processCalls)->toBe(0)
        ->and($provider->inquireCalls)->toBe(1)
        ->and($result['outcome'])->toBe('inquiry_not_required')
        ->and($result['accepted'])->toBeFalse()
        ->and($order->status)->toBe('failed')
        ->and($tx->status)->toBe('failed')
        ->and($tx->reconciliation_required)->toBeFalse();
})->with(['success', 'pending', 'timeout']);

it('rejects provider reference mismatch and missing reference while allowing matching reference', function (
    ?string $inquiryRef,
    string $expectedOutcome,
    bool $expectedAccepted,
    string $expectedOrderStatus,
    string $expectedTxStatus,
    bool $expectedReconciliationRequired,
) {
    $suffix = $inquiryRef ?? 'NULL';
    [$order] = createHardeningFixture("ORD-REF-{$suffix}", 'processing');

    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'test_provider',
        'provider_reference_id' => 'REF-LOCAL-MATCH',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    $provider = new class($inquiryRef) implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
    {
        public int $processCalls = 0;

        public int $inquireCalls = 0;

        public function __construct(private readonly ?string $inquiryRef) {}

        public function providerName(): string
        {
            return 'test_provider';
        }

        public function process(Order $order, ?string $idempotencyKey = null): array
        {
            $this->processCalls++;

            return ['status' => 'success'];
        }

        public function inquireStatus(
            string $idempotencyKey,
            ?string $providerReferenceId = null,
            ?Order $order = null,
        ): TopUpStatusInquiryResult {
            $this->inquireCalls++;

            return new TopUpStatusInquiryResult(
                status: TopUpStatusInquiryResult::STATUS_SUCCESS,
                providerReferenceId: $this->inquiryRef,
                definitive: true,
                responsePayload: ['checked' => true],
            );
        }
    };

    app()->instance(TopUpProviderInterface::class, $provider);

    $result = app(TopUpRecoveryService::class)->inquireAndReconcile($order->order_number);

    $order->refresh();
    $tx->refresh();

    expect($provider->processCalls)->toBe(0)
        ->and($provider->inquireCalls)->toBe(1)
        ->and($result['outcome'])->toBe($expectedOutcome)
        ->and($result['accepted'])->toBe($expectedAccepted)
        ->and($order->status)->toBe($expectedOrderStatus)
        ->and($tx->status)->toBe($expectedTxStatus)
        ->and($tx->reconciliation_required)->toBe($expectedReconciliationRequired)
        ->and($tx->provider_reference_id)->toBe('REF-LOCAL-MATCH');
})->with([
    'mismatched reference' => ['REF-WRONG-999', 'reference_mismatch', false, 'processing', 'reconciling', true],
    'missing reference when local exists' => [null, 'missing_provider_reference', false, 'processing', 'reconciling', true],
    'valid matching reference' => ['REF-LOCAL-MATCH', 'reconciled_success', true, 'success', 'success', false],
]);
