<?php

namespace App\Services\Admin;

use App\Models\ProductProviderMapping;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminProviderMappingService
{
    private const DEFAULT_PER_PAGE = 15;

    private const MAX_PER_PAGE = 50;

    public function __construct(
        private readonly AdminAuditLogger $auditLogger,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $query = ProductProviderMapping::query()
            ->with(['product.game']);

        if (isset($filters['product_id'])) {
            $query->where('product_id', (int) $filters['product_id']);
        }

        if (isset($filters['provider']) && is_string($filters['provider']) && trim($filters['provider']) !== '') {
            $query->forProvider($filters['provider']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        if (isset($filters['q']) && is_string($filters['q']) && trim($filters['q']) !== '') {
            $needle = strtolower(trim($filters['q']));
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle);
            $pattern = "%{$escaped}%";

            $query->where(function ($subQuery) use ($pattern): void {
                $subQuery
                    ->whereRaw("LOWER(provider_product_code) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(provider_game_code, '')) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(provider) LIKE ? ESCAPE '\\'", [$pattern]);
            });
        }

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return $query
            ->orderBy('product_id')
            ->orderBy('priority')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function show(ProductProviderMapping $mapping): ProductProviderMapping
    {
        return $mapping->load(['product.game']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $admin, array $data, ?Request $request = null): ProductProviderMapping
    {
        return DB::transaction(function () use ($admin, $data, $request): ProductProviderMapping {
            $mapping = ProductProviderMapping::create([
                'product_id' => (int) $data['product_id'],
                'provider' => strtolower(trim((string) $data['provider'])),
                'provider_product_code' => trim((string) $data['provider_product_code']),
                'provider_game_code' => isset($data['provider_game_code']) && trim((string) $data['provider_game_code']) !== ''
                    ? trim((string) $data['provider_game_code'])
                    : null,
                'provider_currency' => strtoupper(trim((string) ($data['provider_currency'] ?? 'IDR'))),
                'provider_cost' => $data['provider_cost'] ?? null,
                'account_rules' => $data['account_rules'] ?? null,
                'priority' => (int) ($data['priority'] ?? 1),
                'is_active' => false,
            ]);

            $this->auditLogger->log(
                admin: $admin,
                action: 'provider_mapping.created',
                targetType: 'product_provider_mapping',
                targetId: $mapping->id,
                description: "Created provider mapping [{$mapping->provider}:{$mapping->provider_product_code}] for product #{$mapping->product_id}.",
                metadata: [
                    'product_id' => $mapping->product_id,
                    'provider' => $mapping->provider,
                    'provider_product_code' => $mapping->provider_product_code,
                    'provider_game_code' => $mapping->provider_game_code,
                    'provider_currency' => $mapping->provider_currency,
                    'priority' => $mapping->priority,
                    'is_active' => (bool) $mapping->is_active,
                ],
                request: $request,
            );

            return $mapping->load(['product.game']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(
        User $admin,
        ProductProviderMapping $mapping,
        array $data,
        ?Request $request = null,
    ): ProductProviderMapping {
        return DB::transaction(function () use ($admin, $mapping, $data, $request): ProductProviderMapping {
            $before = [];
            $after = [];
            $attributes = [];

            foreach ([
                'product_id',
                'provider',
                'provider_product_code',
                'provider_game_code',
                'provider_currency',
                'provider_cost',
                'account_rules',
                'priority',
                'is_active',
            ] as $field) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }

                $oldValue = $mapping->getAttribute($field);
                $newValue = $data[$field];

                if ($this->normalizeAuditValue($field, $oldValue) === $this->normalizeAuditValue($field, $newValue)) {
                    continue;
                }

                $attributes[$field] = $newValue;
                $before[$field] = $this->normalizeAuditValue($field, $oldValue);
                $after[$field] = $this->normalizeAuditValue($field, $newValue);
            }

            if ($attributes === []) {
                return $mapping->fresh(['product.game']);
            }

            $mapping->update($attributes);
            $fresh = $mapping->fresh(['product.game']);

            $this->auditLogger->log(
                admin: $admin,
                action: 'provider_mapping.updated',
                targetType: 'product_provider_mapping',
                targetId: $mapping->id,
                description: "Updated provider mapping #{$mapping->id} [{$fresh->provider}:{$fresh->provider_product_code}].",
                metadata: [
                    'product_id' => $fresh->product_id,
                    'provider' => $fresh->provider,
                    'provider_product_code' => $fresh->provider_product_code,
                    'updated_fields' => array_keys($before),
                    'before' => $before,
                    'after' => $after,
                ],
                request: $request,
            );

            return $fresh;
        });
    }

    public function updateStatus(
        User $admin,
        ProductProviderMapping $mapping,
        bool $isActive,
        ?Request $request = null,
    ): ProductProviderMapping {
        return DB::transaction(function () use ($admin, $mapping, $isActive, $request): ProductProviderMapping {
            $previousStatus = (bool) $mapping->is_active;

            if ($previousStatus === $isActive) {
                return $mapping->loadMissing(['product.game']);
            }

            $mapping->update(['is_active' => $isActive]);

            $action = $isActive
                ? 'provider_mapping.activated'
                : 'provider_mapping.deactivated';

            $this->auditLogger->log(
                admin: $admin,
                action: $action,
                targetType: 'product_provider_mapping',
                targetId: $mapping->id,
                description: ($isActive ? 'Activated' : 'Deactivated')." provider mapping #{$mapping->id} [{$mapping->provider}:{$mapping->provider_product_code}].",
                metadata: [
                    'product_id' => $mapping->product_id,
                    'provider' => $mapping->provider,
                    'provider_product_code' => $mapping->provider_product_code,
                    'before' => ['is_active' => $previousStatus],
                    'after' => ['is_active' => $isActive],
                ],
                request: $request,
            );

            return $mapping->fresh(['product.game']);
        });
    }

    private function normalizeAuditValue(string $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field) {
            'product_id', 'priority' => (int) $value,
            'is_active' => (bool) $value,
            'provider_cost' => number_format((float) $value, 2, '.', ''),
            default => $value,
        };
    }
}
