<?php

namespace App\Services\Admin;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class AdminPaymentService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    private const SNAP_IN_FLIGHT_TIMEOUT_SECONDS = 60;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{payments: LengthAwarePaginator<int, Payment>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = Payment::query()
            ->with([
                'order:id,order_number,user_id,product_id,product_name_snapshot,price_snapshot,game_account_id,game_server_id,status',
                'order.user:id,name,email',
                'order.product:id,game_id,name',
                'order.product.game:id,name,slug',
            ]);

        if (is_string($filters['q'] ?? null)) {
            $this->applySearch($query, $filters['q']);
        }

        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $query->where('payments.status', $filters['status']);
        }

        if (is_string($filters['payment_method'] ?? null) && $filters['payment_method'] !== '') {
            $query->where('payments.payment_method', trim($filters['payment_method']));
        }

        if (
            array_key_exists('needs_reconciliation', $filters)
            && $filters['needs_reconciliation'] !== null
            && $filters['needs_reconciliation'] !== ''
        ) {
            $needsReconciliation = filter_var($filters['needs_reconciliation'], FILTER_VALIDATE_BOOLEAN);
            $this->applyReconciliationFilter($query, $needsReconciliation);
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $startUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)
                ->startOfDay()
                ->utc();
            $query->where('payments.created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $endUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)
                ->endOfDay()
                ->utc();
            $query->where('payments.created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        $query->orderByDesc('payments.created_at')->orderByDesc('payments.id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'payments' => $query->paginate($perPage),
            'filters' => $this->getFilterOptions(),
        ];
    }

    public function show(Payment $payment): Payment
    {
        return $payment->load([
            'order:id,order_number,user_id,product_id,product_name_snapshot,price_snapshot,game_account_id,game_server_id,status',
            'order.user:id,name,email',
            'order.product:id,game_id,name',
            'order.product.game:id,name,slug',
            'order.payments',
        ]);
    }

    /**
     * @param  Builder<Payment>  $query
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
        $midtransOrderCol = $query->qualifyColumn('midtrans_order_id');
        $midtransTxCol = $query->qualifyColumn('midtrans_transaction_id');
        $numericId = ctype_digit($trimmed) && strlen($trimmed) <= 18 ? (int) $trimmed : null;

        $query->where(function (Builder $subQuery) use ($midtransOrderCol, $midtransTxCol, $pattern, $numericId): void {
            $subQuery->whereRaw("LOWER({$midtransOrderCol}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(COALESCE({$midtransTxCol}, '')) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('order', function (Builder $orderQuery) use ($pattern): void {
                    $orderNumberCol = $orderQuery->qualifyColumn('order_number');
                    $orderQuery->whereRaw("LOWER({$orderNumberCol}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('user', function (Builder $userQuery) use ($pattern): void {
                            $nameCol = $userQuery->qualifyColumn('name');
                            $emailCol = $userQuery->qualifyColumn('email');
                            $userQuery->whereRaw("LOWER({$nameCol}) LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER({$emailCol}) LIKE ? ESCAPE '!'", [$pattern]);
                        });
                });

            if ($numericId !== null && $numericId > 0) {
                $subQuery->orWhere('payments.id', $numericId);
            }
        });
    }

    /**
     * @param  Builder<Payment>  $query
     */
    private function applyReconciliationFilter(Builder $query, bool $needsReconciliation): void
    {
        $staleCutoff = now()->subSeconds(self::SNAP_IN_FLIGHT_TIMEOUT_SECONDS)->format('Y-m-d H:i:s');

        $matchesRecon = static function (Builder $reconQuery) use ($staleCutoff): void {
            $reconQuery->where('payments.status', PaymentStatus::CHALLENGED->value)
                ->orWhereRaw("COALESCE(payments.provider_status, '') = ?", [Payment::PROVIDER_STATUS_LATE_SETTLEMENT])
                ->orWhere(function (Builder $uncertain): void {
                    $uncertain->where('payments.status', PaymentStatus::PENDING->value)
                        ->where('payments.provider_status', 'snap_uncertain');
                })
                ->orWhere(function (Builder $stale) use ($staleCutoff): void {
                    $stale->where('payments.status', PaymentStatus::PENDING->value)
                        ->whereNull('payments.snap_token')
                        ->where('payments.provider_status', 'requesting_snap')
                        ->whereNotNull('payments.snap_requested_at')
                        ->where('payments.snap_requested_at', '<=', $staleCutoff);
                })
                ->orWhere(function (Builder $lateSettlement): void {
                    $lateSettlement->where('payments.status', PaymentStatus::PAID->value)
                        ->whereHas('order', function (Builder $orderQuery): void {
                            $orderQuery->whereNotIn('status', ['paid', 'processing', 'success']);
                        });
                });
        };

        if ($needsReconciliation) {
            $query->where($matchesRecon);

            return;
        }

        $query->whereNot($matchesRecon);
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterOptions(): array
    {
        $paymentMethods = Cache::remember(
            'admin:payments:filter_options:methods',
            now()->addSeconds(30),
            static fn (): array => Payment::query()
                ->whereNotNull('payment_method')
                ->where('payment_method', '!=', '')
                ->distinct()
                ->orderBy('payment_method')
                ->pluck('payment_method')
                ->values()
                ->all()
        );

        return [
            'statuses' => array_map(
                static fn (PaymentStatus $status): string => $status->value,
                PaymentStatus::cases()
            ),
            'payment_methods' => $paymentMethods,
        ];
    }
}
