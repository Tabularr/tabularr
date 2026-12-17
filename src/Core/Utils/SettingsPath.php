<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/**
 * The name of a Settings page as a sentence writes it, such as "Settings → Libraries", held on
 * one line, and the one way Tabularr writes such a name.
 *
 * A browser may end a line at any space, so a plain "Settings → Media Table" can leave
 * "Settings →" alone at the end of a line and put the page's name on the next one. Each value
 * here joins "Settings", the arrow, and the page's name with no-break spaces, so the name
 * moves to the next line whole. A step after the page, such as a section, may start a new
 * line before its own arrow but never after it, and a step longer than `HELD_LENGTH`
 * characters keeps its own spaces, so a name too long for a line wraps inside itself instead
 * of running past its box.
 *
 * Each case is a constant expression, so a class constant, an attribute, and a task option's
 * description can name a page through it. The cases match `App\Web\Config\SettingsDestination`
 * page for page, which `SettingsPathTest` holds. `SettingsPathOnOneLineTest` refuses a
 * "Settings →" written anywhere else in the source, and `web/assets/js/app/core.js`
 * `settingsPath()` writes the same text in the browser.
 */
#[ScriptTaskApi('The one way Tabularr writes the name of a Settings page, so no line ends at "Settings →".')]
enum SettingsPath: string
{
    case MediaTable = "Settings\u{00A0}→\u{00A0}Media\u{00A0}Table";
    case Libraries = "Settings\u{00A0}→\u{00A0}Libraries";
    case Scanning = "Settings\u{00A0}→\u{00A0}Scanning";
    case Connections = "Settings\u{00A0}→\u{00A0}Connections";
    case Metadata = "Settings\u{00A0}→\u{00A0}Metadata";
    case Tags = "Settings\u{00A0}→\u{00A0}Title\u{00A0}Tags";
    case FileNaming = "Settings\u{00A0}→\u{00A0}File\u{00A0}Naming";
    case Trash = "Settings\u{00A0}→\u{00A0}Trash";
    case Tasks = "Settings\u{00A0}→\u{00A0}Tasks";
    case Subtitles = "Settings\u{00A0}→\u{00A0}Subtitles";
    case TaskPresets = "Settings\u{00A0}→\u{00A0}Task\u{00A0}Presets";
    case ScriptTasks = "Settings\u{00A0}→\u{00A0}Script\u{00A0}Tasks";
    case Schedules = "Settings\u{00A0}→\u{00A0}Schedules";
    case Triggers = "Settings\u{00A0}→\u{00A0}Triggers";
    case General = "Settings\u{00A0}→\u{00A0}General";
    case Keyboard = "Settings\u{00A0}→\u{00A0}Keyboard";
    case Desktop = "Settings\u{00A0}→\u{00A0}Desktop";
    case Security = "Settings\u{00A0}→\u{00A0}Security";
    case Notifications = "Settings\u{00A0}→\u{00A0}Notifications";
    case Tools = "Settings\u{00A0}→\u{00A0}Media\u{00A0}Tools";
    case Database = "Settings\u{00A0}→\u{00A0}Database";
    case Backups = "Settings\u{00A0}→\u{00A0}Backups";
    case SystemSchedules = "Settings\u{00A0}→\u{00A0}System\u{00A0}Schedules";
    case Status = "Settings\u{00A0}→\u{00A0}Status";
    case Events = "Settings\u{00A0}→\u{00A0}Events";
    case Logs = "Settings\u{00A0}→\u{00A0}Logs";
    case Developer = "Settings\u{00A0}→\u{00A0}Developer";
    case About = "Settings\u{00A0}→\u{00A0}About";

    /** The longest step, in characters, whose words stay on one line; a longer step wraps between its words. */
    public const int HELD_LENGTH = 24;

    /** The arrow after the first step, which no line ends before or after. */
    public const string FIRST_ARROW = "\u{00A0}→\u{00A0}";

    /** The arrow before each later step, where a line may end before the arrow but not after it. */
    public const string LATER_ARROW = " →\u{00A0}";

    /** This page followed by a section or another step inside it, as in "Settings → Media Tools → Custom Executable Paths". */
    public function then(string $step, string ...$steps): string
    {
        $path = $this->value;
        foreach ([$step, ...$steps] as $next) {
            $path .= self::LATER_ARROW . self::held($next);
        }

        return $path;
    }

    /**
     * A path whose steps are not one of Tabularr's own pages, such as another app's menu in
     * "Settings → UI in Radarr", held together the same way.
     */
    public static function of(string $first, string $second, string ...$steps): string
    {
        $path = self::held($first) . self::FIRST_ARROW . self::held($second);
        foreach ($steps as $next) {
            $path .= self::LATER_ARROW . self::held($next);
        }

        return $path;
    }

    /** One step with no-break spaces between its words, unless it is longer than `HELD_LENGTH` characters. */
    public static function held(string $step): string
    {
        return mb_strlen($step) > self::HELD_LENGTH ? $step : str_replace(' ', "\u{00A0}", $step);
    }

    /**
     * The path with plain spaces, for text a terminal prints, such as an installer's report,
     * where no browser wraps the line and a line is cut at a count of bytes.
     */
    public function plain(): string
    {
        return 'Settings → ' . $this->page();
    }

    /** The page's name alone, as in "Media Table". */
    public function page(): string
    {
        return str_replace("\u{00A0}", ' ', substr($this->value, strlen('Settings' . self::FIRST_ARROW)));
    }
}
