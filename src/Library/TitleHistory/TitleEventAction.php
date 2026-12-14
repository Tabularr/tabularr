<?php

declare(strict_types=1);

namespace App\Library\TitleHistory;

/**
 * What one row of the Title History, `media_title_events`, records. The numbers are the ones the
 * triggers of {@see \App\Core\Database\Schema\CurrentSchema::titleHistoryStatements()} write, and
 * `TitleHistoryTriggersTest` keeps the two in step.
 */
enum TitleEventAction: int
{
    /** The title's folder moved or was renamed. `value` holds the old folder. */
    case Folder = 1;

    /** Another title was merged into this one. `other_title_id` is that title, and `value` holds what Split Apart needs. */
    case Merged = 2;

    /** This title was merged into another, `other_title_id`. */
    case MergedInto = 3;

    /** A title merged into this one was split apart from it. */
    case Split = 4;

    /** This title was split apart from the title it was merged into. */
    case SplitFrom = 5;

    /** A tag was turned on by a person, or by Tabularr for a person. `value` holds the tag id. */
    case TagOn = 10;

    /** A tag was turned off by a person, or by Tabularr for a person. `value` holds the tag id. */
    case TagOff = 11;

    /** A match, Not on a provider, an episode order, or a hiding changed. `value` holds the old and new parts. */
    case ProviderChoice = 20;

    /** A metadata choice changed. `value` holds the old and new parts. */
    case MetadataChoice = 21;

    /** The folder name was kept on purpose, changed, or let go. */
    case FolderNameKept = 22;

    /** An app tag link was hidden on the title or shown again. */
    case TagLinkHidden = 23;

    /** An episode was matched by hand, or the match was cleared. */
    case EpisodeMatch = 24;
}
