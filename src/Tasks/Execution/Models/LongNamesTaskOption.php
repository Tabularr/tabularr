<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Declares the Long Name Handling option every rename task lists, which overrides the
 * `library.long_names` setting for one run.
 *
 * Its default, File Naming Setting, leaves the setting in charge. Any other value is a
 * {@see LongNameMode} the run applies to each new name it writes.
 */
final class LongNamesTaskOption
{
    public const string KEY = 'long_names';

    /** The value that leaves `library.long_names` in charge, and the default of every task. */
    public const string APP_SETTING = 'app_setting';

    /**
     * The choices, shared by the task field and the bulk rename dialog.
     *
     * @var list<array{value: string, label: string}>
     */
    public const array CHOICES = [
        ['value' => self::APP_SETTING, 'label' => 'File Naming Setting'],
        ['value' => LongNameMode::Refuse->value, 'label' => 'Refuse'],
        ['value' => LongNameMode::FitFileNames->value, 'label' => 'Fit File Names'],
        ['value' => LongNameMode::FitWindowsPaths->value, 'label' => 'Fit Windows Paths'],
    ];

    /**
     * The schema entry each rename task lists in its own `optionsSchema`.
     *
     * @var array{key: string, type: string, label: string, description: string, options: list<array{value: string, label: string}>, folded: bool}
     */
    public const array FIELD = [
        'key'         => self::KEY,
        'type'        => 'select',
        'label'       => 'Long Name Handling',
        'description' => 'A new name longer than a file name can hold, which is 255 characters on a local Windows drive and 255 bytes on Linux, on macOS, and on a network share, or a path past the Windows Path Limit under Fit Windows Paths, is shortened or refused. File Naming Setting follows ' . LongNamePolicy::SETTINGS_REFERENCE . '.',
        'options'     => self::CHOICES,
        'folded'      => true,
    ];

    private function __construct() {}

    /** The mode the run chose, or null when the setting decides. */
    public static function override(TaskRunOptions $options): ?LongNameMode
    {
        return self::parse(Cast::toString($options->get(self::KEY, self::APP_SETTING)));
    }

    /** The mode a submitted choice names, or null for File Naming Setting and any unknown value. */
    public static function parse(string $choice): ?LongNameMode
    {
        return LongNameMode::tryFrom(trim($choice));
    }
}
