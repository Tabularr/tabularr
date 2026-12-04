<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Cover\CoverTaskOptions;

/**
 * The two Cover Burned-In Subtitles built-ins.
 *
 * As {@see FixBuiltInPresets} does, each preset sets every cover option and every Fix switch
 * and tunable, so choosing one returns a run to exactly those values. The cleaning languages
 * and corrections are left to the task.
 */
final class CoverBuiltInPresets
{
    /**
     * The task defaults: the Advanced One-Line Reshape fix with two-speaker subtitles joined
     * onto one line, then the measured cover. The user's sample joins them by hand.
     */
    public const array STANDARD = [
        ...FixBuiltInPresets::ONE_LINE_RESHAPE,
        'join_dialogue' => true,
        ...CoverTaskOptions::DEFAULTS,
    ];

    /** Standard Cover with the fix stage off, for a subtitle already fixed. */
    public const array WITHOUT_FIX = [
        ...self::STANDARD,
        CoverTaskOptions::FIX_FIRST => false,
    ];

    public const array PRESETS = [
        ['key' => 'standard', 'name' => 'Standard Cover', 'options' => self::STANDARD,
            'description' => 'Each subtitle is shaped toward one wide line, with two speakers joined onto it, then covered with the measured timing and box. These are the task defaults.'],
        ['key' => 'without-fix', 'name' => 'Cover Without Fix', 'options' => self::WITHOUT_FIX,
            'description' => 'Each subtitle is covered as it is, with the measured timing and box. It suits a subtitle already fixed.'],
    ];
}
