<?php

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class AdminAuditLogService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{audit_logs: LengthAwarePaginator<int, AdminAuditLog>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = AdminAuditLog::query()
            ->with(['adminUser:id,name,email']);

        if (is_string($filters['q'] ?? null)) {
            $this->applySearch($query, $filters['q']);
        }

        if (is_string($filters['action'] ?? null) && trim($filters['action']) !== '') {
            $query->where('admin_audit_logs.action', trim($filters['action']));
        }

        if (isset($filters['admin_user_id']) && $filters['admin_user_id'] !== '') {
            $query->where('admin_audit_logs.admin_user_id', (int) $filters['admin_user_id']);
        }

        if (is_string($filters['target_type'] ?? null) && trim($filters['target_type']) !== '') {
            $query->where('admin_audit_logs.target_type', trim($filters['target_type']));
        }

        $timezone = (string) config('app.timezone', 'UTC');

        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $startUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['from'], $timezone)
                ->startOfDay()
                ->utc();
            $query->where('admin_audit_logs.created_at', '>=', $startUtc->format('Y-m-d H:i:s'));
        }

        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $endUtc = CarbonImmutable::createFromFormat('Y-m-d', $filters['to'], $timezone)
                ->endOfDay()
                ->utc();
            $query->where('admin_audit_logs.created_at', '<=', $endUtc->format('Y-m-d H:i:s'));
        }

        $query->orderByDesc('admin_audit_logs.created_at')->orderByDesc('admin_audit_logs.id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'audit_logs' => $query->paginate($perPage),
            'filters' => Cache::remember(
                'admin:audit_logs:filter_options',
                now()->addSeconds(30),
                static fn (): array => [
                    'actions' => AdminAuditLog::query()
                        ->select('action')
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action')
                        ->values()
                        ->all(),
                    'target_types' => AdminAuditLog::query()
                        ->whereNotNull('target_type')
                        ->select('target_type')
                        ->distinct()
                        ->orderBy('target_type')
                        ->pluck('target_type')
                        ->values()
                        ->all(),
                    'admins' => User::query()
                        ->select(['id', 'name', 'email'])
                        ->whereIn('id', AdminAuditLog::query()->select('admin_user_id')->distinct())
                        ->orderBy('name')
                        ->orderBy('id')
                        ->get()
                        ->map(static fn (User $admin): array => [
                            'id' => $admin->id,
                            'name' => $admin->name,
                            'email' => $admin->email,
                        ])
                        ->values()
                        ->all(),
                ]
            ),
        ];
    }

    /**
     * @param  Builder<AdminAuditLog>  $query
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
        $actionCol = $query->qualifyColumn('action');
        $targetTypeCol = $query->qualifyColumn('target_type');
        $descriptionCol = $query->qualifyColumn('description');
        $numericId = ctype_digit($trimmed) && strlen($trimmed) <= 18 ? (int) $trimmed : null;

        $query->where(function (Builder $subQuery) use (
            $actionCol,
            $targetTypeCol,
            $descriptionCol,
            $pattern,
            $numericId
        ): void {
            $subQuery->whereRaw("LOWER({$actionCol}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(COALESCE({$targetTypeCol}, '')) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(COALESCE({$descriptionCol}, '')) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('adminUser', function (Builder $adminQuery) use ($pattern): void {
                    $nameCol = $adminQuery->qualifyColumn('name');
                    $emailCol = $adminQuery->qualifyColumn('email');
                    $adminQuery->whereRaw("LOWER({$nameCol}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER({$emailCol}) LIKE ? ESCAPE '!'", [$pattern]);
                });

            if ($numericId !== null && $numericId > 0) {
                $subQuery->orWhere($subQuery->qualifyColumn('id'), $numericId)
                    ->orWhere($subQuery->qualifyColumn('target_id'), $numericId);
            }
        });
    }
}
