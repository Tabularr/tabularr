<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\State\TitleTagSourceKind;
use App\Web\Query\TitleTagHistoryEntry;

/**
 * Says what changed a tag on a title, where, and by whom, for the tooltip of each tag and the
 * History section of Edit Title Tags: the tooltip "Added by the Auto Tagging rule “4K”, Dec 12,
 * 2026", and the History line "The tag “4K” was removed by a change in Lab Plex." A change read
 * from a connection was made there by a person or a program Tabularr does not know, so the line
 * names the connection. The date follows the date format of Settings.
 */
final readonly class TitleTagChangeText
{
    public function __construct(private DateFormatter $dates) {}

    /** The tooltip of a tag that is on: its last change. */
    public function lastChange(EffectiveTitleTag $tag): string
    {
        return 'Added ' . self::who($tag->sourceKind, $tag->sourceName, $tag->viaName) . ', ' . $this->day($tag->changedAt);
    }

    /** One line of the History section, such as "The tag “4K” was removed by a change in Lab Plex." */
    public function historyLine(TitleTagHistoryEntry $entry): string
    {
        $line = 'The tag “' . $entry->tagLabel . '” was ' . ($entry->added ? 'added ' : 'removed ') . self::who($entry->sourceKind, $entry->sourceName, $entry->viaName) . '.';
        if ($entry->conflictWith === null) {
            return $line;
        }

        return $line . ($entry->added
            ? ' Another change removed it between the same two syncs, and an addition wins.'
            : ' Another change added it between the same two syncs, and an addition wins, so the tag stayed.');
    }

    /** The date of a change, in the date format of Settings. */
    public function day(string $at): string
    {
        return $this->dates->day($this->dates->localDate($at));
    }

    /** Who made a change and where, after "added" or "removed". */
    private static function who(TitleTagSourceKind $kind, string $sourceName, string $viaName): string
    {
        return match ($kind) {
            TitleTagSourceKind::Person => $viaName !== '' ? 'by you in the ' . $viaName . NameMark::fromStars(' section of *Edit Title Tags*') : 'by you in Tabularr',
            TitleTagSourceKind::Connection => 'by a change in ' . ($sourceName !== '' ? $sourceName : 'a connection that was deleted since'),
            TitleTagSourceKind::Rule => $sourceName !== '' ? NameMark::fromStars('by the *Auto Tagging* rule “') . $sourceName . '”' : NameMark::fromStars('by an *Auto Tagging* rule that was deleted since'),
            TitleTagSourceKind::Tabularr => 'by Tabularr when it merged two tags or two titles',
        };
    }
}
