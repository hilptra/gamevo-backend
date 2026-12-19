<?php

namespace App\Models;

use App\Services\Catalog\CatalogQueryService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Platform extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(static function (): void {
            CatalogQueryService::forgetActiveFilterOptionsCache();
        });

        static::deleted(static function (): void {
            CatalogQueryService::forgetActiveFilterOptionsCache();
        });
    }

    public function games(): BelongsToMany
    {
        return $this->belongsToMany(Game::class, 'game_platform', 'platform_id', 'game_id');
    }
}
