<?php

namespace App\Services\Admin;

use App\Models\TopUpTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class AdminTopUpService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    /**
     * @var list<string>
     */
    private const STATUSES = [
        'pending',
        'in_flight',
        'reconciling',
        'success',
        'failed',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{top_ups: LengthAwarePaginator<int, TopUpTransaction>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = TopUpTransaction::query()
            ->with([
                'order:id,order_number,user_id,product_id,product_name_snapshot,price_snapshot,game_account_id,game_server_id,status',
                'order.user:id,name,email',
                'order.product:id,game_id,name',
                'order.product.game:id,name,slug',
                'order.payment',
            ]);

        if (is_string($filters['q'] ?? null)) {
            $this->applySearch($query, $filters['q']);
        }

        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $query->where('top_up_transactions.status', $filters['status']);
        }

        if (is_string($filters['provider'] ?? null) && $filters['provider'] !== '') {
            $query->where('top_up_transactions.provider', trim($filters['provider']));
        }

        if (
            array_key_exists('reconciliation_required', $filters)
            && $filters['reconciliation_required'] !== null
            && $filters['reconciliation_required'] !== ''
        ) {
            $reconciliationRequired = filter_var($filters['reconciliation_required'], FILTER_VALIDATE_BOOLEAN);
            $query->where('top_up_transactions.reconciliation_required', $reconciliationRequired);
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $startUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)
                ->startOfDay()
                ->utc();
            $query->where('top_up_transactions.created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $endUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)
                ->endOfDay()
                ->utc();
            $query->where('top_up_transactions.created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        $query->orderByDesc('top_up_transactions.created_at')
            ->orderByDesc('top_up_transactions.id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'top_ups' => $query->paginate($perPage),
            'filters' => $this->getFilterOptions(),
        ];
    }

    public function show(TopUpTransaction $topUpTransaction): TopUpTransaction
    {
        return $topUpTransaction->load([
            'order:id,order_number,user_id,product_id,product_name_snapshot,price_snapshot,game_account_id,game_server_id,status',
            'order.user:id,name,email',
            'order.product:id,game_id,name',
            'order.product.game:id,name,slug',
            'order.payment',
        ]);
    }

    /**
     * @param  Builder<TopUpTransaction>  $query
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
        $refCol = $query->qualifyColumn('provider_reference_id');
        $numericId = ctype_digit($trimmed) && strlen($trimmed) <= 18 ? (int) $trimmed : null;

        $query->where(function (Builder $subQuery) use ($refCol, $pattern, $numericId): void {
            $subQuery->whereRaw("LOWER(COALESCE({$refCol}, '')) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('order', function (Builder $orderQuery) use ($pattern): void {
                    $orderNumberCol = $orderQuery->qualifyColumn('order_number');
                    $accountCol = $orderQuery->qualifyColumn('game_account_id');
                    $orderQuery->whereRaw("LOWER({$orderNumberCol}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER({$accountCol}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('user', function (Builder $userQuery) use ($pattern): void {
                            $nameCol = $userQuery->qualifyColumn('name');
                            $emailCol = $userQuery->qualifyColumn('email');
                            $userQuery->whereRaw("LOWER({$nameCol}) LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("LOWER({$emailCol}) LIKE ? ESCAPE '!'", [$pattern]);
                        });
                });

            if ($numericId !== null && $numericId > 0) {
                $subQuery->orWhere('top_up_transactions.id', $numericId);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterOptions(): array
    {
        $providers = Cache::remember(
            'admin:top_ups:filter_options:providers',
            now()->addSeconds(30),
            static fn (): array => TopUpTransaction::query()
                ->whereNotNull('provider')
                ->where('provider', '!=', '')
                ->distinct()
                ->orderBy('provider')
                ->pluck('provider')
                ->values()
                ->all()
        );

        return [
            'statuses' => self::STATUSES,
            'providers' => $providers,
        ];
    }
}
