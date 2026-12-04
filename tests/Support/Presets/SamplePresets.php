<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

/**
 * Preset files as a person pastes them, and what would hurt a visitor if it got through.
 */
final class SamplePresets
{
    /**
     * A style preset. Its parts can be replaced.
     *
     * @param array<string, mixed> $style
     */
    public static function style(string $name = 'Quiet Quality', array $style = [], string $icon = 'fa-gem', string $color = 'style-teal'): string
    {
        return self::file('style', $name, ['version' => 2, 'styles' => [$style + [
            'columns'    => [['source' => 'release', 'field' => 'quality_name']],
            'operator'   => 'contains',
            'values'     => ['remux'],
            'when'       => [],
            'decoration' => ['icon' => $icon, 'iconColor' => '', 'borderColor' => '', 'fillColor' => $color, 'textColor' => '', 'iconOnly' => false],
        ]]]);
    }

    /**
     * @param list<string> $values
     */
    public static function filter(string $name = 'Only Remuxes', array $values = ['remux']): string
    {
        return self::file('filter', $name, ['rules' => [['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => $values]]]);
    }

    public static function column(string $name = 'Short List', string $label = ''): string
    {
        return self::file('column', $name, [['key' => 'file.filename', 'enabled' => true, 'label' => $label], ['key' => 'video.resolution', 'enabled' => true]]);
    }

    /**
     * A tag set of one group, two tags, and two rules. Its parts can be replaced.
     *
     * @param array<string, mixed> $tag what the first tag holds beside its own
     * @param array<string, mixed> $rule what the first rule holds beside its own
     * @param array<string, mixed> $config what the set holds beside its own
     */
    public static function tagSet(string $name = 'Quality Marks', array $tag = [], array $rule = [], array $config = []): string
    {
        return self::file('tag_set', $name, $config + [
            'groups' => [['key' => 'video', 'name' => 'Video', 'color' => 'style-violet', 'icon' => 'fa-film']],
            'tags'   => [
                $tag + ['key' => 'remux', 'label' => 'Remux', 'color' => 'style-teal', 'icon' => 'fa-compact-disc', 'group' => 'video'],
                ['key' => 'atmos', 'label' => 'Atmos', 'color' => '#ff8800', 'icon' => 'fa-volume-high', 'media_panel' => false],
            ],
            'rules'  => [
                $rule + ['name' => 'Remux', 'description' => 'Tags a remux.', 'tags' => ['remux'], 'assignment_mode' => 'maintain', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['remux']]]],
                ['name' => 'Atmos', 'tags' => ['atmos'], 'assignment_mode' => 'add_only', 'file_match_mode' => 'any_file', 'conditions' => [['source' => 'audio', 'field' => 'format_commercial_if_any', 'operator' => 'contains', 'values' => ['Atmos']]]],
            ],
        ]);
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function file(string $kind, string $name, array $config): string
    {
        return json_encode(['version' => 1, 'made_with' => '0.1.0-beta', 'preset_type' => $kind, 'name' => $name, 'config' => $config], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
