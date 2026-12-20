<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeRefusal;

/**
 * The words the Tracks Preset Builder shows for a recipe's values, which a template's settings
 * in words read too.
 */
final class TrackPresetLabels
{
    /** The badge of a preset or a template whose recipe can remove a track. */
    public const string REMOVES_TRACKS = 'Removes Tracks';

    /** What the badge's tooltip says. */
    public const string REMOVES_TRACKS_TIP = 'These settings can remove tracks. The old file stays in the trash until it is deleted from it.';

    /** What a launch says before it runs presets that can remove tracks. */
    public const string REMOVES_TRACKS_NOTE = 'A chosen preset can remove tracks from the files it runs on. The old files stay in the trash until they are deleted from it.';

    /** @var array<string, string> */
    public const array KINDS = TrackRecipeRefusal::KINDS;

    /** @var array<string, string> */
    public const array SETTINGS = TrackRecipeRefusal::SETTINGS;

    /** @var array<string, string> */
    public const array KEEP_MODES = ['leave' => 'Leave as Is', 'only' => 'Only These Languages', 'except' => 'All Except These', 'none' => 'None'];

    /** @var array<string, string> */
    public const array KEEP_OPTIONS = [
        'keep_forced' => 'Keep Forced Tracks in Any Language',
        'remove_commentary' => 'Also Remove All Commentary Tracks',
        'remove_sdh' => 'Also Remove All SDH Tracks',
        'remove_no_language' => 'Also ' . NameMark::OPEN . 'Remove Tracks' . NameMark::CLOSE . ' with ' . NameMark::OPEN . 'No Language' . NameMark::CLOSE,
        'one_per_language' => 'Also Remove Extra Tracks of One Language',
    ];

    /** @var array<string, string> */
    public const array IF_NONE_MATCH = ['remove' => 'Remove Them', 'keep_all' => 'Keep All Tracks', 'skip_file' => 'Skip the File'];

    /** @var array<string, string> */
    public const array CRITERIA = [
        'language' => 'Language', 'channels' => 'Channels', 'format' => 'Format', 'bitrate' => 'Bitrate',
        'commentary' => 'Commentary', 'audio_description' => 'Audio Description', 'forced' => 'Forced', 'sdh' => 'SDH',
    ];

    /** @var array<string, array<string, string>> The directions of a criterion that counts, and of the rest under ''. */
    public const array DIRECTIONS = [
        'channels' => ['descending' => 'Most First', 'ascending' => 'Fewest First'],
        'bitrate' => ['descending' => 'Highest First', 'ascending' => 'Lowest First'],
        '' => ['first' => 'First', 'last' => 'Last'],
    ];

    /** @var array<string, string> */
    public const array STARTING_TRACKS = ['leave' => 'Leave as Is', 'position' => 'Track Number', 'original_language' => 'Original Language', 'language' => 'A Language', 'none' => 'None'];

    /** @var array<string, string> */
    public const array FLAG_MODES = ['leave' => 'Leave as Is', 'from_title' => 'From Title', 'clear' => 'Clear'];

    /** @var array<string, string> */
    public const array NAMES_MODES = ['leave' => 'Leave as Is', 'language_name' => 'Language Name', 'template' => 'Template', 'clear' => 'Clear'];

    /** @var array<string, string> */
    public const array NAMES_ROLES = [
        'forced' => 'Forced', 'hearing_impaired' => 'SDH', 'visual_impaired' => 'Audio Description',
        'commentary' => 'Commentary', 'original' => 'Original',
    ];

    /** @var array<string, string> */
    public const array RULE_SOURCES = ['audio' => 'Audio', 'text' => 'Subtitles', 'video' => 'Video', 'any' => 'Any Track', 'file' => 'File'];

    /** @var array<string, string> */
    public const array RULE_FIELDS = TrackRecipeRefusal::RULE_FIELDS;

    /** @var array<string, string> */
    public const array RULE_OPERATORS = [
        'equals' => '=', 'not_equals' => '≠', 'equals_field' => 'is the original', 'not_equals_field' => 'is not the original',
        'contains' => 'contains', 'not_contains' => 'does not contain', 'matches_regex' => 'matches pattern',
        'not_matches_regex' => 'does not match pattern', 'is_blank' => 'is empty', 'is_not_blank' => 'is not empty',
        'greater_than' => '>', 'greater_or_equal' => '≥', 'less_than' => '<', 'less_or_equal' => '≤',
        'is_true' => 'is on', 'is_false' => 'is off',
    ];

    /** @var array<string, string> */
    public const array RULE_ACTIONS = [
        'remove' => 'Remove the Track', 'keep' => 'Keep the Track', 'language' => 'Set the Language',
        'title' => 'Set the Title', 'title_language_name' => 'Name by Language', 'title_template' => 'Title from Template',
        'append' => 'Add to Title End', 'prepend' => 'Add to Title Start', 'replace' => 'Replace in Title',
        'flag' => 'Set a Flag',
    ];

    /** @var array<string, string> */
    public const array FLAGS = [
        'default' => 'Default', 'forced' => 'Forced', 'enabled' => 'Enabled', 'hearing_impaired' => 'Hearing Impaired (SDH)',
        'visual_impaired' => 'Visually Impaired (AD)', 'commentary' => 'Commentary', 'original' => 'Original',
    ];

    private function __construct() {}

    /** @return array<string, string> The labels of the directions a sort criterion takes. */
    public static function directions(string $criterion): array
    {
        return self::DIRECTIONS[$criterion] ?? self::DIRECTIONS[''];
    }
}
