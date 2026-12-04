<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The Script badge beside a script task's name, in the task monitor and the task history.
 *
 * Run Task shows the same text and title through {@see TaskLabels}.
 */
final class ScriptTaskBadge
{
    public const string TEXT = 'Script';

    public const string TITLE = 'A task added as a PHP file in the tasks folder.';

    public static function html(): string
    {
        return Badge::html(self::TEXT, BadgeTone::Muted, small: true, attributes: ['data-tooltip' => self::TITLE]);
    }
}
