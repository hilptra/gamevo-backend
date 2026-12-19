<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TopUpTransaction;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminDashboardService
{
    private const RECENT_ORDERS_LIMIT = 10;

    private const ATTENTION_ITEMS_LIMIT = 10;

    private const BEST_SELLING_LIMIT = 5;

    private const RECENT_ACTIVITIES_LIMIT = 10;

    /**
     * @var array<int, string>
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
     * @var array<int, string>
     */
    private const PAYMENT_STATUSES = [
        'pending',
        'paid',
        'challenged',
        'failed',
        'cancelled',
        'expired',
        'refunded',
    ];

    /**
     * @var array<int, string>
     */
    private const TOP_UP_STATUSES = [
        'pending',
        'in_flight',
        'reconciling',
        'success',
        'failed',
    ];

    /**
     * Compute read-only operational analytics, charts, and widgets for the admin dashboard.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMetrics(array $filters = []): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $now = CarbonImmutable::now($timezone);

        $toDate = isset($filters['to']) && is_string($filters['to'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)->startOfDay()
            : $now->startOfDay();
        $fromDate = isset($filters['from']) && is_string($filters['from'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)->startOfDay()
            : $toDate->subDays(29);

        $groupBy = isset($filters['group_by']) && is_string($filters['group_by'])
            ? $filters['group_by']
            : $this->resolveAutoGroupBy($fromDate, $toDate);

        $startUtc = $fromDate->startOfDay()->utc();
        $endUtc = $toDate->endOfDay()->utc();
        $offsetSeconds = (int) $fromDate->offset;

        $compareFromStr = isset($filters['compare_from']) && is_string($filters['compare_from'])
            ? $filters['compare_from']
            : null;
        $compareToStr = isset($filters['compare_to']) && is_string($filters['compare_to'])
            ? $filters['compare_to']
            : null;

        $cacheKey = 'admin:dashboard:metrics:'.md5(json_encode([
            $startUtc->format('Y-m-d H:i:s'),
            $endUtc->format('Y-m-d H:i:s'),
            $compareFromStr,
            $compareToStr,
            $groupBy,
            $timezone,
        ], JSON_THROW_ON_ERROR));

        return Cache::remember($cacheKey, now()->addSeconds(20), function () use (
            $fromDate,
            $toDate,
            $startUtc,
            $endUtc,
            $offsetSeconds,
            $groupBy,
            $timezone,
            $compareFromStr,
            $compareToStr
        ): array {
            $summary = $this->computeSummaryForRange($startUtc, $endUtc);
            $comparison = null;

            if ($compareFromStr !== null && $compareToStr !== null) {
                $compareFrom = CarbonImmutable::createFromFormat('Y-m-d', $compareFromStr, $timezone)->startOfDay();
                $compareTo = CarbonImmutable::createFromFormat('Y-m-d', $compareToStr, $timezone)->startOfDay();
                $compareSummary = $this->computeSummaryForRange(
                    $compareFrom->startOfDay()->utc(),
                    $compareTo->endOfDay()->utc()
                );

                $comparison = [
                    'from' => $compareFrom->toDateString(),
                    'to' => $compareTo->toDateString(),
                    'metrics' => $this->buildComparisonMetrics($summary, $compareSummary),
                ];
            }

            $buckets = $this->buildBucketSkeleton($fromDate, $toDate, $groupBy);
            $revenueSeries = $this->computeRevenueSeries($buckets, $startUtc, $endUtc, $groupBy, $offsetSeconds, $timezone);
            $transactionSeries = $this->computeTransactionSeries($buckets, $startUtc, $endUtc, $groupBy, $offsetSeconds, $timezone);
            $bestSelling = $this->computeBestSelling($startUtc, $endUtc);

            return [
                'filters' => [
                    'from' => $fromDate->toDateString(),
                    'to' => $toDate->toDateString(),
                    'compare_from' => $comparison['from'] ?? null,
                    'compare_to' => $comparison['to'] ?? null,
                    'group_by' => $groupBy,
                    'timezone' => $timezone,
                ],
                // Backward-compatible top-level summary fields from Phase 6A.1
                'total_orders' => $summary['total_orders'],
                'orders_by_status' => $summary['orders_by_status'],
                'total_revenue' => $summary['total_revenue'],
                'payments_needing_reconciliation' => $summary['payments_needing_reconciliation'],
                'top_ups_needing_reconciliation' => $summary['top_ups_needing_reconciliation'],
                'top_ups_by_status' => $summary['top_ups_by_status'],
                'summary' => [
                    'total_orders' => $summary['total_orders'],
                    'total_revenue' => $summary['total_revenue'],
                    'successful_top_ups' => $summary['successful_top_ups'],
                    'payments_needing_reconciliation' => $summary['payments_needing_reconciliation'],
                    'top_ups_needing_reconciliation' => $summary['top_ups_needing_reconciliation'],
                    'comparison' => $comparison,
                ],
                'charts' => [
                    'revenue_over_time' => $revenueSeries,
                    'transaction_trends' => $transactionSeries,
                    'payment_comparison' => $summary['payments_by_status'],
                    'top_up_trends' => $summary['top_ups_by_status'],
                    'best_selling_games' => $bestSelling['games'],
                    'best_selling_products' => $bestSelling['products'],
                    'order_status_distribution' => $summary['orders_by_status'],
                ],
                'widgets' => [
                    'recent_orders' => $this->fetchRecentOrders($startUtc, $endUtc),
                    'payment_status_summary' => $summary['payments_by_status'],
                    'top_up_status_summary' => $summary['top_ups_by_status'],
                    'attention_items' => $this->fetchAttentionItems($startUtc, $endUtc),
                    'best_selling_games' => $bestSelling['games'],
                    'best_selling_products' => $bestSelling['products'],
                    'recent_admin_activities' => $this->fetchRecentAdminActivities(),
                ],
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function computeSummaryForRange(CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        $rawOrderCounts = Order::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $ordersByStatus = [];
        $totalOrders = 0;

        foreach (self::ORDER_STATUSES as $status) {
            $count = (int) ($rawOrderCounts[$status] ?? 0);
            $ordersByStatus[$status] = $count;
            $totalOrders += $count;
        }

        $paidRevenue = Payment::query()
            ->where('status', PaymentStatus::PAID->value)
            ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$startStr, $endStr])
            ->sum('amount');

        $rawPaymentCounts = Payment::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $paymentsByStatus = [];
        foreach (self::PAYMENT_STATUSES as $status) {
            $paymentsByStatus[$status] = (int) ($rawPaymentCounts[$status] ?? 0);
        }

        $paymentsNeedingReconciliation = Payment::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->where(function ($query): void {
                $query->where(function ($pendingUncertain): void {
                    $pendingUncertain->where('status', PaymentStatus::PENDING->value)
                        ->where('provider_status', 'snap_uncertain');
                })
                    ->orWhere('status', PaymentStatus::CHALLENGED->value)
                    ->orWhere('provider_status', Payment::PROVIDER_STATUS_LATE_SETTLEMENT)
                    ->orWhere(function ($lateSettlement): void {
                        $lateSettlement->where('status', PaymentStatus::PAID->value)
                            ->whereHas('order', function ($orderQuery): void {
                                $orderQuery->whereNotIn('status', ['paid', 'processing', 'success']);
                            });
                    });
            })
            ->count();

        $reconCondition = DB::connection()->getDriverName() === 'pgsql'
            ? "reconciliation_required IS TRUE OR status = 'reconciling'"
            : "reconciliation_required = 1 OR status = 'reconciling'";

        $rawTopUpStats = TopUpTransaction::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->selectRaw("status, COUNT(*) as aggregate, SUM(CASE WHEN {$reconCondition} THEN 1 ELSE 0 END) as recon_aggregate")
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $topUpsByStatus = [];
        $topUpsNeedingReconciliation = 0;

        foreach (self::TOP_UP_STATUSES as $status) {
            $row = $rawTopUpStats->get($status);
            $topUpsByStatus[$status] = (int) ($row?->aggregate ?? 0);
            $topUpsNeedingReconciliation += (int) ($row?->recon_aggregate ?? 0);
        }

        return [
            'total_orders' => $totalOrders,
            'orders_by_status' => $ordersByStatus,
            'total_revenue' => number_format((float) $paidRevenue, 2, '.', ''),
            'successful_top_ups' => $topUpsByStatus['success'],
            'payments_by_status' => $paymentsByStatus,
            'payments_needing_reconciliation' => $paymentsNeedingReconciliation,
            'top_ups_by_status' => $topUpsByStatus,
            'top_ups_needing_reconciliation' => $topUpsNeedingReconciliation,
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @return array<string, array<string, int|float|string|null>>
     */
    private function buildComparisonMetrics(array $current, array $previous): array
    {
        $metrics = [];

        foreach (['total_orders', 'successful_top_ups', 'payments_needing_reconciliation', 'top_ups_needing_reconciliation'] as $key) {
            $curr = (int) $current[$key];
            $prev = (int) $previous[$key];
            $metrics[$key] = [
                'current' => $curr,
                'previous' => $prev,
                'change_percent' => $this->calculateChangePercent((float) $curr, (float) $prev),
            ];
        }

        $currRev = (float) $current['total_revenue'];
        $prevRev = (float) $previous['total_revenue'];
        $metrics['total_revenue'] = [
            'current' => (string) $current['total_revenue'],
            'previous' => (string) $previous['total_revenue'],
            'change_percent' => $this->calculateChangePercent($currRev, $prevRev),
        ];

        return $metrics;
    }

    private function calculateChangePercent(float $current, float $previous): ?float
    {
        if ($previous == 0.0) {
            return $current == 0.0 ? 0.0 : null;
        }

        return round((($current - $previous) / $previous) * 100, 2);
    }

    private function resolveAutoGroupBy(CarbonImmutable $from, CarbonImmutable $to): string
    {
        $days = (int) $from->diffInDays($to) + 1;

        if ($days <= 31) {
            return 'day';
        }

        if ($days <= 180) {
            return 'week';
        }

        if ($days <= 730) {
            return 'month';
        }

        return 'year';
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    private function buildBucketSkeleton(CarbonImmutable $from, CarbonImmutable $to, string $groupBy): array
    {
        $buckets = [];

        if ($groupBy === 'day') {
            $cursor = $from->startOfDay();
            while ($cursor->lte($to)) {
                $key = $cursor->format('Y-m-d');
                $buckets[] = ['key' => $key, 'label' => $key];
                $cursor = $cursor->addDay();
            }

            return $buckets;
        }

        if ($groupBy === 'week') {
            $cursor = $from->startOfWeek(CarbonInterface::MONDAY);
            $endWeek = $to->startOfWeek(CarbonInterface::MONDAY);
            while ($cursor->lte($endWeek)) {
                $key = $cursor->format('Y-m-d');
                $buckets[] = ['key' => $key, 'label' => "Minggu {$key}"];
                $cursor = $cursor->addWeek();
            }

            return $buckets;
        }

        if ($groupBy === 'month') {
            $cursor = $from->startOfMonth();
            $endMonth = $to->startOfMonth();
            while ($cursor->lte($endMonth)) {
                $key = $cursor->format('Y-m');
                $buckets[] = ['key' => $key, 'label' => $key];
                $cursor = $cursor->addMonth();
            }

            return $buckets;
        }

        $cursor = $from->startOfYear();
        $endYear = $to->startOfYear();
        while ($cursor->lte($endYear)) {
            $key = $cursor->format('Y');
            $buckets[] = ['key' => $key, 'label' => $key];
            $cursor = $cursor->addYear();
        }

        return $buckets;
    }

    /**
     * @param  array<int, array{key: string, label: string}>  $buckets
     * @return array<int, array{bucket: string, label: string, revenue: string, paid_transactions_count: int}>
     */
    private function computeRevenueSeries(
        array $buckets,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        string $groupBy,
        int $offsetSeconds,
        string $timezone
    ): array {
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');
        $expr = $this->bucketSqlExpression('COALESCE(paid_at, created_at)', $groupBy, $offsetSeconds, $timezone);

        $rows = Payment::query()
            ->where('status', PaymentStatus::PAID->value)
            ->whereRaw('COALESCE(paid_at, created_at) BETWEEN ? AND ?', [$startStr, $endStr])
            ->selectRaw("{$expr} as bucket, SUM(amount) as revenue, COUNT(*) as paid_count")
            ->groupByRaw($expr)
            ->get()
            ->keyBy('bucket');

        $series = [];
        foreach ($buckets as $bucket) {
            $row = $rows->get($bucket['key']);
            $series[] = [
                'bucket' => $bucket['key'],
                'label' => $bucket['label'],
                'revenue' => number_format((float) ($row?->revenue ?? 0), 2, '.', ''),
                'paid_transactions_count' => (int) ($row?->paid_count ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @param  array<int, array{key: string, label: string}>  $buckets
     * @return array<int, array{bucket: string, label: string, orders_count: int, payments_by_status: array<string, int>}>
     */
    private function computeTransactionSeries(
        array $buckets,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        string $groupBy,
        int $offsetSeconds,
        string $timezone
    ): array {
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        $orderExpr = $this->bucketSqlExpression('created_at', $groupBy, $offsetSeconds, $timezone);
        $orderRows = Order::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->selectRaw("{$orderExpr} as bucket, COUNT(*) as aggregate")
            ->groupByRaw($orderExpr)
            ->pluck('aggregate', 'bucket');

        $payExpr = $this->bucketSqlExpression('created_at', $groupBy, $offsetSeconds, $timezone);
        $paymentRows = Payment::query()
            ->whereBetween('created_at', [$startStr, $endStr])
            ->selectRaw("{$payExpr} as bucket, status, COUNT(*) as aggregate")
            ->groupByRaw("{$payExpr}, status")
            ->get();

        $paymentsByBucket = [];
        foreach ($paymentRows as $row) {
            $bucketKey = (string) $row->bucket;
            $statusValue = $row->status instanceof PaymentStatus ? $row->status->value : (string) $row->status;
            $paymentsByBucket[$bucketKey][$statusValue] = (int) $row->aggregate;
        }

        $series = [];
        foreach ($buckets as $bucket) {
            $key = $bucket['key'];
            $statusMap = [];
            foreach (self::PAYMENT_STATUSES as $status) {
                $statusMap[$status] = $paymentsByBucket[$key][$status] ?? 0;
            }

            $series[] = [
                'bucket' => $key,
                'label' => $bucket['label'],
                'orders_count' => (int) ($orderRows[$key] ?? 0),
                'payments_by_status' => $statusMap,
            ];
        }

        return $series;
    }

    /**
     * Build cross-database (PostgreSQL / SQLite) bucket grouping expression in application timezone.
     * Uses validated literal timezone/offset values so SELECT and GROUP BY expressions are identical for PostgreSQL.
     */
    private function bucketSqlExpression(string $column, string $groupBy, int $offsetSeconds, string $timezone): string
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $safeTimezone = in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
            $shifted = "timezone('{$safeTimezone}', ({$column} AT TIME ZONE 'UTC'))";

            return match ($groupBy) {
                'day' => "to_char({$shifted}, 'YYYY-MM-DD')",
                'week' => "to_char(date_trunc('week', {$shifted}), 'YYYY-MM-DD')",
                'month' => "to_char({$shifted}, 'YYYY-MM')",
                'year' => "to_char({$shifted}, 'YYYY')",
            };
        }

        $safeOffset = (int) $offsetSeconds;
        $modifier = ($safeOffset >= 0 ? '+' : '').$safeOffset.' seconds';

        return match ($groupBy) {
            'day' => "strftime('%Y-%m-%d', {$column}, '{$modifier}')",
            'week' => "date({$column}, '{$modifier}', '-' || ((CAST(strftime('%w', datetime({$column}, '{$modifier}')) AS INTEGER) + 6) % 7) || ' days')",
            'month' => "strftime('%Y-%m', {$column}, '{$modifier}')",
            'year' => "strftime('%Y', {$column}, '{$modifier}')",
        };
    }

    /**
     * @return array{
     *     games: array<int, array<string, mixed>>,
     *     products: array<int, array<string, mixed>>
     * }
     */
    private function computeBestSelling(CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        $baseQuery = DB::table('orders')
            ->join('products', 'orders.product_id', '=', 'products.id')
            ->join('games', 'products.game_id', '=', 'games.id')
            ->where('orders.status', 'success')
            ->whereBetween('orders.created_at', [$startStr, $endStr])
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', PaymentStatus::REFUNDED->value);
            });

        $games = (clone $baseQuery)
            ->selectRaw('games.id as game_id, games.name as game_name, games.slug as game_slug, COUNT(orders.id) as successful_transactions_count, SUM(orders.price_snapshot) as total_revenue')
            ->groupBy('games.id', 'games.name', 'games.slug')
            ->orderByDesc('successful_transactions_count')
            ->orderByDesc('total_revenue')
            ->limit(self::BEST_SELLING_LIMIT)
            ->get()
            ->map(fn (object $row): array => [
                'game_id' => (int) $row->game_id,
                'game_name' => (string) $row->game_name,
                'game_slug' => (string) $row->game_slug,
                'successful_transactions_count' => (int) $row->successful_transactions_count,
                'total_revenue' => number_format((float) $row->total_revenue, 2, '.', ''),
            ])
            ->all();

        $products = (clone $baseQuery)
            ->selectRaw('products.id as product_id, products.name as product_name, games.id as game_id, games.name as game_name, COUNT(orders.id) as successful_transactions_count, SUM(orders.price_snapshot) as total_revenue')
            ->groupBy('products.id', 'products.name', 'games.id', 'games.name')
            ->orderByDesc('successful_transactions_count')
            ->orderByDesc('total_revenue')
            ->limit(self::BEST_SELLING_LIMIT)
            ->get()
            ->map(fn (object $row): array => [
                'product_id' => (int) $row->product_id,
                'product_name' => (string) $row->product_name,
                'game_id' => (int) $row->game_id,
                'game_name' => (string) $row->game_name,
                'successful_transactions_count' => (int) $row->successful_transactions_count,
                'total_revenue' => number_format((float) $row->total_revenue, 2, '.', ''),
            ])
            ->all();

        return [
            'games' => $games,
            'products' => $products,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRecentOrders(CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        return Order::query()
            ->with(['product.game:id,name,slug', 'payment', 'topUpTransaction:id,order_id,status'])
            ->whereBetween('created_at', [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')])
            ->latest('id')
            ->limit(self::RECENT_ORDERS_LIMIT)
            ->get()
            ->map(fn (Order $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'game_name' => $order->product?->game?->name,
                'product_name' => $order->product_name_snapshot,
                'price' => (string) $order->price_snapshot,
                'status' => $order->status,
                'payment_status' => $order->payment?->status?->value,
                'top_up_status' => $order->topUpTransaction?->status,
                'created_at' => $order->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array{
     *     payments: array<int, array<string, mixed>>,
     *     top_ups: array<int, array<string, mixed>>
     * }
     */
    private function fetchAttentionItems(CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        $payments = Payment::query()
            ->with(['order:id,order_number,status'])
            ->whereBetween('created_at', [$startStr, $endStr])
            ->where(function ($query): void {
                $query->where(function ($pendingUncertain): void {
                    $pendingUncertain->where('status', PaymentStatus::PENDING->value)
                        ->where('provider_status', 'snap_uncertain');
                })
                    ->orWhere('status', PaymentStatus::CHALLENGED->value)
                    ->orWhere('provider_status', Payment::PROVIDER_STATUS_LATE_SETTLEMENT)
                    ->orWhere(function ($lateSettlement): void {
                        $lateSettlement->where('status', PaymentStatus::PAID->value)
                            ->whereHas('order', function ($orderQuery): void {
                                $orderQuery->whereNotIn('status', ['paid', 'processing', 'success']);
                            });
                    });
            })
            ->latest('id')
            ->limit(self::ATTENTION_ITEMS_LIMIT)
            ->get()
            ->map(fn (Payment $payment): array => [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'order_number' => $payment->order?->order_number,
                'order_status' => $payment->order?->status,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'payment_status' => $payment->status->value,
                'provider_status' => $payment->provider_status,
                'amount' => (string) $payment->amount,
                'created_at' => $payment->created_at?->toIso8601String(),
            ])
            ->all();

        $topUps = TopUpTransaction::query()
            ->with(['order:id,order_number,status'])
            ->whereBetween('created_at', [$startStr, $endStr])
            ->where(function ($query): void {
                $query->where('reconciliation_required', true)
                    ->orWhere('status', 'reconciling');
            })
            ->latest('id')
            ->limit(self::ATTENTION_ITEMS_LIMIT)
            ->get()
            ->map(fn (TopUpTransaction $tx): array => [
                'top_up_transaction_id' => $tx->id,
                'order_id' => $tx->order_id,
                'order_number' => $tx->order?->order_number,
                'order_status' => $tx->order?->status,
                'status' => $tx->status,
                'reconciliation_required' => (bool) $tx->reconciliation_required,
                'attempt_count' => $tx->attempt_count,
                'submitted_at' => $tx->submitted_at?->toIso8601String(),
            ])
            ->all();

        return [
            'payments' => $payments,
            'top_ups' => $topUps,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRecentAdminActivities(): array
    {
        return AdminAuditLog::query()
            ->with(['adminUser:id,name'])
            ->latest('id')
            ->limit(self::RECENT_ACTIVITIES_LIMIT)
            ->get()
            ->map(fn (AdminAuditLog $log): array => [
                'id' => $log->id,
                'admin_name' => $log->adminUser?->name,
                'action' => $log->action,
                'target_type' => $log->target_type,
                'target_id' => $log->target_id,
                'description' => $log->description,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
