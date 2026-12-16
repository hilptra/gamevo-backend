<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AdminUserService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    /**
     * @var list<string>
     */
    private const ROLES = [
        'customer',
        'admin',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{users: LengthAwarePaginator<int, User>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = User::query();
        $this->applyActivityAggregates($query);

        if (is_string($filters['q'] ?? null)) {
            $this->applySearch($query, $filters['q']);
        }

        if (is_string($filters['role'] ?? null) && $filters['role'] !== '') {
            $query->where('users.role', $filters['role']);
        }

        if (
            array_key_exists('verified', $filters)
            && $filters['verified'] !== null
            && $filters['verified'] !== ''
        ) {
            $verified = filter_var($filters['verified'], FILTER_VALIDATE_BOOLEAN);
            if ($verified) {
                $query->whereNotNull('users.email_verified_at');
            } else {
                $query->whereNull('users.email_verified_at');
            }
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $startUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)
                ->startOfDay()
                ->utc();
            $query->where('users.created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $endUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)
                ->endOfDay()
                ->utc();
            $query->where('users.created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        $query->orderByDesc('users.created_at')->orderByDesc('users.id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'users' => $query->paginate($perPage),
            'filters' => [
                'roles' => self::ROLES,
            ],
        ];
    }

    public function show(User $user): User
    {
        $query = User::query()->whereKey($user->id);
        $this->applyActivityAggregates($query);

        return $query->firstOrFail();
    }

    /**
     * Attach grouped derived-table aggregates without correlated per-row subqueries
     * or Cartesian join multiplication.
     *
     * @param  Builder<User>  $query
     */
    private function applyActivityAggregates(Builder $query): void
    {
        $paidStatus = PaymentStatus::PAID->value;

        $orderStatsSubquery = DB::table('orders')
            ->select('orders.user_id')
            ->selectRaw('COUNT(*) AS orders_count')
            ->selectRaw("SUM(CASE WHEN orders.status = 'success' THEN 1 ELSE 0 END) AS completed_orders_count")
            ->selectRaw(
                'SUM(CASE WHEN EXISTS (SELECT 1 FROM payments WHERE payments.order_id = orders.id AND payments.status = ?) THEN 1 ELSE 0 END) AS paid_orders_count',
                [$paidStatus]
            )
            ->groupBy('orders.user_id');

        $paymentStatsSubquery = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.status', $paidStatus)
            ->select('orders.user_id')
            ->selectRaw('COALESCE(SUM(payments.amount), 0) AS total_spending')
            ->groupBy('orders.user_id');

        $query->select('users.*')
            ->selectRaw('COALESCE(order_stats.orders_count, 0) AS orders_count')
            ->selectRaw('COALESCE(order_stats.paid_orders_count, 0) AS paid_orders_count')
            ->selectRaw('COALESCE(order_stats.completed_orders_count, 0) AS completed_orders_count')
            ->selectRaw('COALESCE(payment_stats.total_spending, 0) AS total_spending')
            ->leftJoinSub($orderStatsSubquery, 'order_stats', 'order_stats.user_id', '=', 'users.id')
            ->leftJoinSub($paymentStatsSubquery, 'payment_stats', 'payment_stats.user_id', '=', 'users.id');
    }

    /**
     * @param  Builder<User>  $query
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
        $nameCol = $query->qualifyColumn('name');
        $emailCol = $query->qualifyColumn('email');
        $numericId = ctype_digit($trimmed) && strlen($trimmed) <= 18 ? (int) $trimmed : null;

        $query->where(function (Builder $subQuery) use ($nameCol, $emailCol, $pattern, $numericId): void {
            $subQuery->whereRaw("LOWER({$nameCol}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER({$emailCol}) LIKE ? ESCAPE '!'", [$pattern]);

            if ($numericId !== null && $numericId > 0) {
                $subQuery->orWhere('users.id', $numericId);
            }
        });
    }
}
