<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductProviderMapping extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'provider',
        'provider_product_code',
        'provider_game_code',
        'provider_currency',
        'provider_cost',
        'account_rules',
        'priority',
        'is_active',
    ];

    protected $casts = [
        'provider_cost' => 'decimal:2',
        'account_rules' => 'array',
        'priority' => 'integer',
        'is_active' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForProvider(Builder $query, string $provider): Builder
    {
        return $query->where('provider', strtolower(trim($provider)));
    }
}
