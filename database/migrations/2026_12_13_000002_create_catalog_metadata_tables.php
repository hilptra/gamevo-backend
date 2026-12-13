<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const MASTER_TABLES = [
        'platforms',
        'genres',
        'tags',
    ];

    /**
     * @var list<array{pivot: string, master: string, foreign: string}>
     */
    private const PIVOT_TABLES = [
        [
            'pivot' => 'game_platform',
            'master' => 'platforms',
            'foreign' => 'platform_id',
        ],
        [
            'pivot' => 'game_genre',
            'master' => 'genres',
            'foreign' => 'genre_id',
        ],
        [
            'pivot' => 'game_tag',
            'master' => 'tags',
            'foreign' => 'tag_id',
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::MASTER_TABLES as $tableName) {
            Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['is_active', 'sort_order'], "{$tableName}_active_sort_index");
            });
        }

        foreach (self::PIVOT_TABLES as $definition) {
            $pivotTable = $definition['pivot'];
            $masterTable = $definition['master'];
            $foreignKey = $definition['foreign'];

            Schema::create($pivotTable, function (Blueprint $table) use ($pivotTable, $masterTable, $foreignKey): void {
                $table->foreignId('game_id')->constrained('games')->cascadeOnDelete();
                $table->foreignId($foreignKey)->constrained($masterTable)->cascadeOnDelete();

                $table->primary(['game_id', $foreignKey]);
                $table->index([$foreignKey, 'game_id'], "{$pivotTable}_{$foreignKey}_game_index");
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (array_reverse(self::PIVOT_TABLES) as $definition) {
            Schema::dropIfExists($definition['pivot']);
        }

        foreach (array_reverse(self::MASTER_TABLES) as $tableName) {
            Schema::dropIfExists($tableName);
        }
    }
};
