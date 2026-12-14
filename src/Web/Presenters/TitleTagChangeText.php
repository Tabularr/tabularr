<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\State\TitleTagSourceKind;
use App\Web\Query\TitleTagHistoryEntry;

/**
 * Says who changed a tag on a title and when, for the tooltip of each tag and the History section
 * of Edit Title Tags: "Added by the rule 4K, Dec 12, 2026", "Removed in Lab Plex, Dec 14, 2026".
 * The date follows the date format of Settings.
 */
final readonly class TitleTagChangeText
{
    public function __construct(private DateFormatter $dates) {}

    /** The tooltip of a tag that is on: its last change. */
    public function lastChange(EffectiveTitleTag $tag): string
    {
        return 'Added ' . self::who($tag->sourceKind, $tag->sourceName, $tag->viaName) . ', ' . $this->day($tag->changedAt);
    }

    /** One line of the History section, such as "4K removed in Lab Plex". */
    public function historyLine(TitleTagHistoryEntry $entry): string
    {
        $line = $entry->tagLabel . ($entry->added ? ' added ' : ' removed ') . self::who($entry->sourceKind, $entry->sourceName, $entry->viaName) . '.';
        if ($entry->conflictWith === null) {
            return $line;
        }

        return $line . ($entry->added
            ? ' It was removed elsewhere between the same two syncs, and an addition wins.'
            : ' It was added elsewhere between the same two syncs, and an addition wins, so the tag stayed.');
    }

    /** The date of a change, in the date format of Settings. */
    public function day(string $at): string
    {
        return $this->dates->day($this->dates->localDate($at));
    }

    private static function who(TitleTagSourceKind $kind, string $sourceName, string $viaName): string
    {
        return match ($kind) {
            TitleTagSourceKind::Person => $viaName !== '' ? 'here in the ' . $viaName . ' section' : 'here',
            TitleTagSourceKind::Connection => 'in ' . ($sourceName !== '' ? $sourceName : 'a connection that was deleted'),
            TitleTagSourceKind::Rule => $sourceName !== '' ? 'by the rule ' . $sourceName : 'by a rule that was deleted',
            TitleTagSourceKind::Tabularr => 'by Tabularr',
        };
    }
}
