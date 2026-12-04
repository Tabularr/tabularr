<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPreset;

/**
 * The presets Edit Tracks applies, in order. Each is a saved preset, a saved preset in a
 * version that is not saved, or a preset that has never been saved.
 *
 * A name built here says which it is, so a finding and the run's record name the version
 * that was applied.
 */
final readonly class TrackPresetChain
{
    public const string UNSAVED_NAME = 'Unsaved Preset';

    private const string MODIFIED_SUFFIX = ' (Modified)';

    /** @param list<array{id: int, recipe: array<string, mixed>|null}> $entries */
    private function __construct(public array $entries) {}

    /**
     * The chain a request posts, as a list of `{id, recipe}`. An entry with a recipe is
     * applied unsaved, and its id is 0 when it has never been saved. An entry with neither,
     * and a saved preset named again, are left out.
     */
    public static function fromRequest(mixed $raw): self
    {
        $entries = [];
        $seen = [];
        foreach (Cast::toList($raw) as $item) {
            $entry = Cast::toStringKeyedArray($item);
            $id = max(0, Cast::toInt($entry['id'] ?? 0, 0));
            $recipe = is_array($entry['recipe'] ?? null) ? Cast::toStringKeyedArray($entry['recipe']) : null;
            if (($id === 0 && $recipe === null) || ($id > 0 && isset($seen[$id]))) {
                continue;
            }
            $seen[$id] = true;
            $entries[] = ['id' => $id, 'recipe' => $recipe];
        }

        return new self($entries);
    }

    /** @return list<int> the ids of the saved presets, in the order they apply */
    public function presetIds(): array
    {
        return array_values(array_filter(array_column($this->entries, 'id'), static fn(int $id): bool => $id > 0));
    }

    /**
     * The presets as applied, in order, each unsaved one with the recipe it was applied with.
     *
     * @param list<TaskPreset> $stored the saved presets {@see self::presetIds()} names
     * @return list<TaskPreset>
     */
    public function presets(array $stored, string $taskKey): array
    {
        $byId = [];
        foreach ($stored as $preset) {
            $byId[$preset->id] = $preset;
        }
        $presets = [];
        foreach ($this->entries as ['id' => $id, 'recipe' => $recipe]) {
            $preset = $byId[$id] ?? null;
            if ($recipe === null) {
                if ($preset !== null) {
                    $presets[] = $preset;
                }
                continue;
            }
            $presets[] = new TaskPreset(
                $id,
                $preset === null ? self::UNSAVED_NAME : $preset->presetName . self::MODIFIED_SUFFIX,
                $taskKey,
                $preset?->description,
                ['track_recipe' => $recipe] + ($preset->options ?? []),
                $preset->createdAt ?? '',
                $preset->updatedAt ?? '',
                null,
                null,
            );
        }

        return $presets;
    }
}
