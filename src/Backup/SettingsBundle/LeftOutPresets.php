<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

/**
 * The presets of a file that an import left out, so what names one is left out too. A preset of
 * the same id or name that was here before holds other options.
 *
 * @phpstan-import-type PresetReference from TaskPresetReferences
 */
final class LeftOutPresets
{
    /** @var array<string, true> */
    private array $taskPresetUids = [];

    /** @var array<string, true> */
    private array $taskPresetNames = [];

    /** @var list<string> */
    private array $renamePresets = [];

    public function addTaskPreset(string $uid, string $taskKey, string $name): void
    {
        if ($uid !== '') {
            $this->taskPresetUids[$uid] = true;
        }
        $this->taskPresetNames[self::nameKey($taskKey, $name)] = true;
    }

    public function addRenamePreset(string $name): void
    {
        $this->renamePresets[] = $name;
    }

    /**
     * Whether a schedule or trigger names a task preset that was left out. A task has one preset of
     * a name, so a reference whose `uid` the file's preset does not have still names it.
     *
     * @param PresetReference $reference
     */
    public function holds(array $reference, string $taskKey): bool
    {
        return $reference['builtin_key'] === ''
            && (isset($this->taskPresetUids[$reference['uid']]) || isset($this->taskPresetNames[self::nameKey($taskKey, $reference['name'])]));
    }

    /** @return list<string> */
    public function renamePresets(): array
    {
        return $this->renamePresets;
    }

    private static function nameKey(string $taskKey, string $name): string
    {
        return $taskKey . ':' . strtolower($name);
    }
}
