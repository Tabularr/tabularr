<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPreset;

/**
 * Every task preset of this installation, indexed the ways a settings bundle names one.
 *
 * A schedule or trigger row refers to a built-in by its `builtin_key` and to a user preset by
 * its `uid`, and each reference holds the name as the fallback. A row id never travels,
 * because it is local to one installation. See docs/TASK_ENGINE.md "Task presets".
 *
 * @phpstan-type PresetReference array{builtin_key: string, uid: string, name: string}
 */
final readonly class TaskPresetReferences
{
    /**
     * @param array<int, TaskPreset> $byId
     * @param array<string, TaskPreset> $byBuiltinKey
     * @param array<string, TaskPreset> $byUid
     * @param array<string, TaskPreset> $byName Keyed by {@see nameKey()}.
     * @param array<string, string> $replaced The stored key of each built-in that left the code, with that of its successor.
     */
    private function __construct(
        private array $byId,
        private array $byBuiltinKey,
        private array $byUid,
        private array $byName,
        private array $replaced,
    ) {}

    /**
     * @param iterable<TaskPreset> $presets
     * @param array<string, string> $replaced The stored key of each built-in that left the code,
     *                                        with that of the built-in that takes its place, so a
     *                                        bundle written before it left still names a preset.
     */
    public static function of(iterable $presets, array $replaced = []): self
    {
        $byId = [];
        $byBuiltinKey = [];
        $byUid = [];
        $byName = [];
        foreach ($presets as $preset) {
            $byId[$preset->id] = $preset;
            if ($preset->builtinKey !== null) {
                $byBuiltinKey[$preset->builtinKey] = $preset;
            }
            if ($preset->uid !== null) {
                $byUid[$preset->uid] = $preset;
            }
            $byName[self::nameKey($preset->taskKey, $preset->presetName)] = $preset;
        }

        return new self($byId, $byBuiltinKey, $byUid, $byName, $replaced);
    }

    /**
     * The references a bundle row writes for these preset ids, in their order. An id with no
     * preset is left out, and a preset without a `uid` travels by its name alone.
     *
     * @param list<int> $presetIds
     * @return list<array<string, string>>
     */
    public function export(array $presetIds): array
    {
        $references = [];
        foreach ($presetIds as $presetId) {
            $preset = $this->byId[$presetId] ?? null;
            if ($preset === null) {
                continue;
            }
            $reference = match (true) {
                $preset->builtinKey !== null => ['builtin_key' => $preset->builtinKey],
                $preset->uid !== null        => ['uid' => $preset->uid],
                default                      => [],
            };
            $references[] = [...$reference, 'name' => $preset->presetName];
        }

        return $references;
    }

    /**
     * The references a bundle row holds, without blank ones. A row of version 7 or later lists
     * them under `presets`, and an older row lists names under `preset_names`.
     *
     * @param array<int|string, mixed> $row
     * @return list<PresetReference>
     */
    public static function read(array $row, bool $portable): array
    {
        $references = [];
        $entries = $row[$portable ? 'presets' : 'preset_names'] ?? null;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if ($portable && !is_array($entry)) {
                continue;
            }
            $entry = $portable ? $entry : ['name' => $entry];
            $reference = [
                'builtin_key' => trim(Cast::toString($entry['builtin_key'] ?? '')),
                'uid'         => trim(Cast::toString($entry['uid'] ?? '')),
                'name'        => trim(Cast::toString($entry['name'] ?? '')),
            ];
            if ($reference !== ['builtin_key' => '', 'uid' => '', 'name' => '']) {
                $references[] = $reference;
            }
        }

        return $references;
    }

    /**
     * Whether every entry of a row's list is a reference. A list that is not, as a hand edit can
     * leave it, names fewer presets than it was written with, and the row runs over more without one.
     *
     * @param array<int|string, mixed> $row
     */
    public static function isReadable(array $row, bool $portable): bool
    {
        $entries = $row[$portable ? 'presets' : 'preset_names'] ?? [];

        return is_array($entries) && count(self::read($row, $portable)) === count($entries);
    }

    /**
     * The preset a reference names: by its `builtin_key` or `uid`, else by its name in $taskKey.
     * A `builtin_key` of a built-in that left the code names the built-in that took its place.
     * A key that matches a preset of another task still answers with it, so the caller reports
     * the task.
     *
     * @param PresetReference $reference
     */
    public function find(array $reference, string $taskKey): ?TaskPreset
    {
        $preset = match (true) {
            $reference['builtin_key'] !== '' => $this->byBuiltinKey[$reference['builtin_key']]
                ?? $this->byBuiltinKey[$this->replaced[$reference['builtin_key']] ?? ''] ?? null,
            $reference['uid'] !== ''         => $this->byUid[$reference['uid']] ?? null,
            default                          => null,
        };

        return $preset ?? ($reference['name'] !== '' ? $this->byName[self::nameKey($taskKey, $reference['name'])] ?? null : null);
    }

    /** A name compared within its task and ignoring case, as `idx_task_presets_task_name` compares it. */
    private static function nameKey(string $taskKey, string $name): string
    {
        return $taskKey . "\n" . strtolower($name);
    }

    /**
     * What the restore report calls a reference: its name, or its key when it has none.
     *
     * @param PresetReference $reference
     */
    public static function label(array $reference): string
    {
        return $reference['name'] !== '' ? $reference['name'] : ($reference['builtin_key'] !== '' ? $reference['builtin_key'] : $reference['uid']);
    }
}
