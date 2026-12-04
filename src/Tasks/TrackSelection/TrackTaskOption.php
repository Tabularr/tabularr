<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

use App\Core\ValueCatalog;
use App\Tasks\Execution\TaskRunOptions;

/** Declares the Tracks fields and reads their resolved values for each file. */
final class TrackTaskOption
{
    public const string REQUIRED_ROLES = 'track_roles';
    public const string EXCLUDED_ROLES = 'excluded_track_roles';
    public const string POSITIONS = 'track_positions';
    public const string POSITIONS_LABEL = 'Required Track Positions';
    public const array DEFAULT_LIST = [];
    public const array DEFAULTS = [self::REQUIRED_ROLES => self::DEFAULT_LIST, self::EXCLUDED_ROLES => self::DEFAULT_LIST, self::POSITIONS => self::DEFAULT_LIST];
    public const array POSITION_DEFAULTS = [self::POSITIONS => self::DEFAULT_LIST];
    public const array POSITION_FIELD = [
        'key' => self::POSITIONS, 'type' => 'tag-input', 'heading' => 'Tracks', 'label' => self::POSITIONS_LABEL,
        'description' => 'Only the tracks at these positions are selected, counting the file\'s subtitle or audio tracks from 1, or last for the final track. Leave blank for every position.',
    ];
    public const array FIELDS = [
        ['key' => self::REQUIRED_ROLES, 'type' => 'tag-input', 'suggest' => ValueCatalog::TrackRole, 'heading' => 'Tracks', 'label' => 'Required Track Roles',
            'description' => 'Tracks with any of these roles are selected, within the language, format, and position choices. Leave blank for every role.'],
        ['key' => self::EXCLUDED_ROLES, 'type' => 'tag-input', 'suggest' => ValueCatalog::TrackRole, 'heading' => 'Tracks', 'label' => 'Excluded Track Roles',
            'description' => 'Tracks with any of these roles are left unchanged, even when another choice selects them. Leave blank to exclude no roles.'],
        self::POSITION_FIELD,
    ];

    /** Reads the current run without retaining a previous file's options. */
    public static function rule(TaskRunOptions $options): TrackSelectionRule
    {
        return new TrackSelectionRule(
            self::values($options->get(self::REQUIRED_ROLES, self::DEFAULT_LIST)),
            self::values($options->get(self::EXCLUDED_ROLES, self::DEFAULT_LIST)),
            self::values($options->get(self::POSITIONS, self::DEFAULT_LIST)),
        );
    }

    /** @return list<string> */
    private static function values(mixed $raw): array
    {
        if ($raw !== null && !is_string($raw) && !is_array($raw)) {
            return ['invalid'];
        }
        $items = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $values = [];
        foreach ($items as $item) {
            if (is_string($item) || is_int($item)) {
                $value = strtolower(trim((string) $item));
                if ($value !== '') {
                    $values[] = $value;
                }
            } else {
                $values[] = 'invalid';
            }
        }
        return array_values(array_unique($values));
    }
}
