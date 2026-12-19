<?php

namespace Database\Seeders;

use App\Models\Game;
use App\Models\Genre;
use App\Models\Platform;
use App\Models\Tag;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GameMetadataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $classifications = [
            'mobile-legends' => [
                'platforms' => ['mobile'],
                'genres' => ['moba'],
                'tags' => ['popular', 'esports'],
            ],
            'free-fire' => [
                'platforms' => ['mobile'],
                'genres' => ['battle-royale', 'shooter'],
                'tags' => ['popular', 'esports'],
            ],
            'pubg-mobile' => [
                'platforms' => ['mobile'],
                'genres' => ['battle-royale', 'shooter'],
                'tags' => ['popular', 'esports'],
            ],
            'call-of-duty-mobile' => [
                'platforms' => ['mobile'],
                'genres' => ['shooter', 'battle-royale'],
                'tags' => ['popular', 'esports'],
            ],
            'honor-of-kings' => [
                'platforms' => ['mobile'],
                'genres' => ['moba'],
                'tags' => ['popular', 'esports'],
            ],
            'arena-of-valor' => [
                'platforms' => ['mobile'],
                'genres' => ['moba'],
                'tags' => ['esports'],
            ],
            'wild-rift' => [
                'platforms' => ['mobile'],
                'genres' => ['moba'],
                'tags' => ['esports'],
            ],
            'genshin-impact' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['action-rpg', 'open-world'],
                'tags' => ['popular', 'gacha', 'cross-platform', 'co-op'],
            ],
            'honkai-star-rail' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['rpg', 'turn-based'],
                'tags' => ['popular', 'gacha', 'cross-platform'],
            ],
            'zenless-zone-zero' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['action-rpg'],
                'tags' => ['popular', 'gacha', 'cross-platform'],
            ],
            'wuthering-waves' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['action-rpg', 'open-world'],
                'tags' => ['popular', 'gacha', 'cross-platform'],
            ],
            'ragnarok-m' => [
                'platforms' => ['mobile'],
                'genres' => ['mmorpg', 'rpg'],
                'tags' => ['co-op'],
            ],
            'roblox' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['sandbox', 'simulation'],
                'tags' => ['popular', 'cross-platform'],
            ],
            'valorant' => [
                'platforms' => ['pc', 'console'],
                'genres' => ['shooter', 'tactical-fps'],
                'tags' => ['popular', 'esports'],
            ],
            'steam-wallet' => [
                'platforms' => ['pc'],
                'genres' => [],
                'tags' => ['digital-wallet'],
            ],
            'minecraft' => [
                'platforms' => ['mobile', 'pc', 'console'],
                'genres' => ['sandbox', 'survival'],
                'tags' => ['popular', 'cross-platform', 'bedrock-edition'],
            ],
            'clash-of-clans' => [
                'platforms' => ['mobile', 'pc'],
                'genres' => ['strategy'],
                'tags' => ['popular'],
            ],
            'clash-royale' => [
                'platforms' => ['mobile', 'pc'],
                'genres' => ['strategy', 'card-battle'],
                'tags' => ['popular', 'esports', 'pvp'],
            ],
            'brawl-stars' => [
                'platforms' => ['mobile'],
                'genres' => ['action', 'shooter'],
                'tags' => ['popular', 'esports', 'pvp'],
            ],
            'sausage-man' => [
                'platforms' => ['mobile'],
                'genres' => ['battle-royale', 'shooter'],
                'tags' => ['casual'],
            ],
        ];

        $platformIdsBySlug = Platform::pluck('id', 'slug');
        $genreIdsBySlug = Genre::pluck('id', 'slug');
        $tagIdsBySlug = Tag::pluck('id', 'slug');
        $gamesBySlug = Game::whereIn('slug', array_keys($classifications))
            ->get()
            ->keyBy('slug');

        DB::transaction(function () use (
            $classifications,
            $platformIdsBySlug,
            $genreIdsBySlug,
            $tagIdsBySlug,
            $gamesBySlug
        ): void {
            foreach ($classifications as $gameSlug => $metadata) {
                $game = $gamesBySlug->get($gameSlug);

                if (! $game) {
                    $this->command?->warn("Game slug [{$gameSlug}] tidak ditemukan; metadata dilewati.");

                    continue;
                }

                $game->platforms()->sync(
                    $this->resolveIds($metadata['platforms'], $platformIdsBySlug, 'platform')
                );
                $game->genres()->sync(
                    $this->resolveIds($metadata['genres'], $genreIdsBySlug, 'genre')
                );
                $game->tags()->sync(
                    $this->resolveIds($metadata['tags'], $tagIdsBySlug, 'tag')
                );
            }
        });
    }

    /**
     * @param  list<string>  $slugs
     * @param  Collection<string, int>  $idsBySlug
     * @return list<int>
     */
    private function resolveIds(array $slugs, Collection $idsBySlug, string $taxonomy): array
    {
        $ids = [];

        foreach ($slugs as $slug) {
            if (! $idsBySlug->has($slug)) {
                throw new \RuntimeException("Master {$taxonomy} dengan slug [{$slug}] belum tersedia.");
            }

            $ids[] = (int) $idsBySlug->get($slug);
        }

        return $ids;
    }
}
