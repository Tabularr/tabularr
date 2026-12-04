<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Config\Icon;
use App\Web\Services\TrackEditor\TrackPresetLabels;

/**
 * One task preset as a combobox option, the shape every preset menu draws. A built-in carries
 * the lock and the Built-in group, which the combobox heads with a heading, and any preset
 * carries its description as a second line, marked as a preset's so the preset descriptions
 * setting of the Media Table settings page decides whether the line shows or becomes the
 * option's hover text. A track preset that removes tracks carries a badge. A menu that lists
 * presets of more than one task groups each preset under its task's label, and a built-in keeps
 * its lock there. `app/task-preset-menu` builds the same shape in the browser.
 */
final class TaskPresetMenuOption
{
    public const string BUILT_IN_GROUP = 'Built-in';

    /**
     * @param string|null $group The task's label, in a menu that lists presets of more than one task.
     * @return array{value: string, label: string, description?: string, presetDescription?: 'menu', group?: string, icon?: string, iconTitle?: string, badge?: string, badgeTone?: string}
     */
    public static function of(TaskPreset $preset, ?string $label = null, ?string $group = null): array
    {
        $option = ['value' => (string) $preset->id, 'label' => $label ?? $preset->presetName];
        $description = trim($preset->description ?? '');
        if ($description !== '') {
            $option['description'] = $description;
            $option['presetDescription'] = 'menu';
        }
        if ($group !== null) {
            $option['group'] = $group;
        }
        if ($preset->isBuiltIn()) {
            $option['group'] ??= self::BUILT_IN_GROUP;
            $option['icon'] = Icon::Locked->classes();
            $option['iconTitle'] = 'Built-in preset';
        }
        if ($preset->removesTracks()) {
            $option['badge'] = TrackPresetLabels::REMOVES_TRACKS;
            $option['badgeTone'] = BadgeTone::Warning->value;
        }

        return $option;
    }
}
