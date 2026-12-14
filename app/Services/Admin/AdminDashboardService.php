<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TopUpTransaction;

class AdminDashboardService
{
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
     * Compute read-only operational metrics for the admin dashboard.
     *
     * @return array{
     *     total_orders: int,
     *     orders_by_status: array<string, int>,
     *     total_revenue: string,
     *     payments_needing_reconciliation: int,
     *     top_ups_needing_reconciliation: int,
     *     top_ups_by_status: array<string, int>
     * }
     */
    public function getMetrics(): array
    {
        $rawOrderCounts = Order::query()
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
            ->sum('amount');

        $paymentsNeedingReconciliation = Payment::query()
            ->where(function ($query): void {
                $query->where(function ($pendingUncertain): void {
                    $pendingUncertain->where('status', PaymentStatus::PENDING->value)
                        ->where('provider_status', 'snap_uncertain');
                })
                    ->orWhere('status', PaymentStatus::CHALLENGED->value)
                    ->orWhere(function ($lateSettlement): void {
                        $lateSettlement->where('status', PaymentStatus::PAID->value)
                            ->whereHas('order', function ($orderQuery): void {
                                $orderQuery->whereNotIn('status', ['paid', 'processing', 'success']);
                            });
                    });
            })
            ->count();

        $rawTopUpCounts = TopUpTransaction::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $topUpsByStatus = [];

        foreach (self::TOP_UP_STATUSES as $status) {
            $topUpsByStatus[$status] = (int) ($rawTopUpCounts[$status] ?? 0);
        }

        $topUpsNeedingReconciliation = TopUpTransaction::query()
            ->where(function ($query): void {
                $query->where('reconciliation_required', true)
                    ->orWhere('status', 'reconciling');
            })
            ->count();

        return [
            'total_orders' => $totalOrders,
            'orders_by_status' => $ordersByStatus,
            'total_revenue' => number_format((float) $paidRevenue, 2, '.', ''),
            'payments_needing_reconciliation' => $paymentsNeedingReconciliation,
            'top_ups_needing_reconciliation' => $topUpsNeedingReconciliation,
            'top_ups_by_status' => $topUpsByStatus,
        ];
    }
}
