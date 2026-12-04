<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaTable\Presets\AdditionalFiles;

/**
 * The states a media file row's status lane can show, highest first.
 *
 * The lane in the select column draws the first state that applies and its hover text lists
 * every one. `row-status.js` and `row-status.css` keep the same names in the same order, which
 * `RowLaneStateTest` holds them to. See docs/LIVE_ROW_UPDATES.md "Status lane".
 */
enum RowLaneState: string
{
    case Failed = 'failed';
    case Running = 'running';
    case Queued = 'queued';
    case AwaitingScan = 'awaiting-scan';
    case Missing = 'missing';
    case Deferred = 'deferred';
    case Blocked = 'blocked';
    case Updated = 'updated';
    case Unchanged = 'unchanged';
    case Match = 'match';
    case Stale = 'stale';

    /** The hover text of a row an Also Show mode shows around the matches of its folder. */
    public const string SAME_FOLDER_TEXT = 'Shown with matching files from the same folder.';

    /** The hover text of a row an Also Show mode shows around the matches of its title. */
    public const string SAME_TITLE_TEXT = 'Shown with matching files for the same title.';

    /** The hover text of a row that no longer matches the filter the table loaded with. */
    public const string STOPPED_MATCHING_TEXT = 'No longer matches the filter. It changed after the table loaded.';

    /**
     * The hover text the server writes for a state it knows at render time, or null for a
     * task state, whose text names the task and is written in the browser.
     */
    public function serverHoverText(): ?string
    {
        return match ($this) {
            self::AwaitingScan => 'Awaiting scan. The file is on disk and not in the library yet.',
            self::Missing => 'Missing from disk. The file is not at its path.',
            self::Match => 'Matches the filter.',
            self::Stale => 'Changed since the scan. The file on disk differs from what the scan recorded.',
            default => null,
        };
    }

    /**
     * The lane's hover text for the given states, one line each in lane order.
     *
     * @param list<self> $states
     */
    public static function hoverText(array $states): string
    {
        $lines = [];
        foreach (self::cases() as $state) {
            $text = $state->serverHoverText();
            if ($text !== null && in_array($state, $states, true)) {
                $lines[] = $text;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Why a row the filter does not match is in the table, or null for a match and for a row
     * no filter judges. A Matching files table holds such a row only after a live update.
     */
    public static function nonMatchText(?bool $filterMatch, AdditionalFiles $mode): ?string
    {
        if ($filterMatch !== false) {
            return null;
        }

        return match ($mode) {
            AdditionalFiles::MatchingFiles => self::STOPPED_MATCHING_TEXT,
            AdditionalFiles::WholeFolder => self::SAME_FOLDER_TEXT,
            AdditionalFiles::WholeTitle => self::SAME_TITLE_TEXT,
        };
    }
}
