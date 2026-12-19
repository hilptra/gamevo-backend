<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class AdminOrderService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    private const SNAP_IN_FLIGHT_TIMEOUT_SECONDS = 60;

    /**
     * @var list<string>
     */
    private const ORDER_STATUSES = [
        'pending',
        'paid',
        'processing',
        'success',
        'failed',
        'expired',
        'cancelled',
    ];

    /**
     * @var list<string>
     */
    private const TOP_UP_STATUSES = [
        'pending',
        'in_flight',
        'reconciling',
        'success',
        'failed',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{orders: LengthAwarePaginator<int, Order>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = Order::query()
            ->with([
                'user:id,name,email',
                'product:id,game_id,name',
                'product.game:id,name,slug',
                'payment',
                'topUpTransaction',
            ]);

        if (is_string($filters['q'] ?? null)) {
            $this->applySearch($query, $filters['q']);
        }

        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $query->where('orders.status', $filters['status']);
        }

        if (is_string($filters['payment_status'] ?? null) && $filters['payment_status'] !== '') {
            $paymentStatus = $filters['payment_status'];
            $query->whereHas('payment', static function (Builder $paymentQuery) use ($paymentStatus): void {
                $paymentQuery->where('status', $paymentStatus);
            });
        }

        if (is_string($filters['top_up_status'] ?? null) && $filters['top_up_status'] !== '') {
            $topUpStatus = $filters['top_up_status'];
            $query->whereHas('topUpTransaction', static function (Builder $topUpQuery) use ($topUpStatus): void {
                $topUpQuery->where('status', $topUpStatus);
            });
        }

        if (array_key_exists('needs_reconciliation', $filters) && $filters['needs_reconciliation'] !== null && $filters['needs_reconciliation'] !== '') {
            $needsReconciliation = filter_var($filters['needs_reconciliation'], FILTER_VALIDATE_BOOLEAN);
            $this->applyReconciliationFilter($query, $needsReconciliation);
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $startUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)
                ->startOfDay()
                ->utc();
            $query->where('orders.created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $endUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)
                ->endOfDay()
                ->utc();
            $query->where('orders.created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        $query->orderByDesc('orders.created_at')->orderByDesc('orders.id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'orders' => $query->paginate($perPage),
            'filters' => $this->getFilterOptions(),
        ];
    }

    public function show(Order $order): Order
    {
        return $order->load([
            'user:id,name,email',
            'product:id,game_id,name',
            'product.game:id,name,slug',
            'payment',
            'payments',
            'topUpTransaction',
        ]);
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applySearch(Builder $query, string $rawSearch): void
    {
        $trimmed = trim($rawSearch);
        if ($trimmed === '') {
            return;
        }

        $escaped = str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower($trimmed, 'UTF-8')
        );

        $pattern = "%{$escaped}%";
        $orderNumberCol = $query->qualifyColumn('order_number');
        $gameAccountCol = $query->qualifyColumn('game_account_id');
        $numericId = ctype_digit($trimmed) && strlen($trimmed) <= 18 ? (int) $trimmed : null;

        $query->where(function (Builder $subQuery) use ($orderNumberCol, $gameAccountCol, $pattern, $numericId): void {
            $subQuery->whereRaw("LOWER({$orderNumberCol}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER({$gameAccountCol}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('user', function (Builder $userQuery) use ($pattern): void {
                    $nameCol = $userQuery->qualifyColumn('name');
                    $emailCol = $userQuery->qualifyColumn('email');
                    $userQuery->whereRaw("LOWER({$nameCol}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER({$emailCol}) LIKE ? ESCAPE '!'", [$pattern]);
                });

            if ($numericId !== null && $numericId > 0) {
                $subQuery->orWhere('orders.id', $numericId);
            }
        });
    }

    /**
     * @param  Builder<Order>  $query
     */
    private function applyReconciliationFilter(Builder $query, bool $needsReconciliation): void
    {
        $staleCutoff = now()->subSeconds(self::SNAP_IN_FLIGHT_TIMEOUT_SECONDS)->format('Y-m-d H:i:s');

        $paymentNeedsRecon = static function (Builder $paymentQuery) use ($staleCutoff): void {
            $paymentQuery->where('status', PaymentStatus::CHALLENGED->value)
                ->orWhere('provider_status', Payment::PROVIDER_STATUS_LATE_SETTLEMENT)
                ->orWhere(function (Builder $uncertain): void {
                    $uncertain->where('status', PaymentStatus::PENDING->value)
                        ->where('provider_status', 'snap_uncertain');
                })
                ->orWhere(function (Builder $stale) use ($staleCutoff): void {
                    $stale->where('status', PaymentStatus::PENDING->value)
                        ->whereNull('snap_token')
                        ->where('provider_status', 'requesting_snap')
                        ->whereNotNull('snap_requested_at')
                        ->where('snap_requested_at', '<=', $staleCutoff);
                })
                ->orWhere(function (Builder $latePaid): void {
                    $latePaid->where('status', PaymentStatus::PAID->value)
                        ->whereHas('order', function (Builder $orderQuery): void {
                            $orderQuery->whereNotIn('status', ['paid', 'processing', 'success']);
                        });
                });
        };

        $topUpNeedsRecon = static function (Builder $topUpQuery): void {
            $topUpQuery->where('reconciliation_required', true)
                ->orWhere('status', 'reconciling');
        };

        if ($needsReconciliation) {
            $query->where(function (Builder $reconQuery) use ($paymentNeedsRecon, $topUpNeedsRecon): void {
                $reconQuery->whereHas('payments', $paymentNeedsRecon)
                    ->orWhereHas('topUpTransaction', $topUpNeedsRecon);
            });

            return;
        }

        $query->whereDoesntHave('payments', $paymentNeedsRecon)
            ->whereDoesntHave('topUpTransaction', $topUpNeedsRecon);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterOptions(): array
    {
        return [
            'order_statuses' => self::ORDER_STATUSES,
            'payment_statuses' => array_map(
                static fn (PaymentStatus $status): string => $status->value,
                PaymentStatus::cases()
            ),
            'top_up_statuses' => self::TOP_UP_STATUSES,
        ];
    }
}
