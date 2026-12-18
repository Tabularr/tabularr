<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The canonical constants for `media_items.kind`, which says what a media_item is for.
 *
 * Three of the items can hold one file each and be the same shape in every column but this one, and
 * before the column existed they were told apart by asking whether the item had
 * `media_entry_items` rows. That question cannot separate a title's own item from a file's
 * dedicated one, because neither has any, which is the defect the column exists to close.
 *
 * A new call site references these constants rather than a string literal. The word `kind` also
 * names a column on `media_titles`, holding movie, series or album, and the two vocabularies are
 * unrelated.
 */
final class MediaItemKind
{
    /**
     * The line of a film's file for a part, found or created by
     * {@see MediaIdentityRepository::lineForTitle()}, with the companions that ride it, so two
     * copies of a film are two such items. Elsewhere it is the title's own item, found or created
     * by {@see MediaIdentityRepository::findOrCreateTitleItem()}, for the companions that named no
     * entry.
     */
    public const string TITLE = 'title';

    /**
     * The line of one file linked to an exact ordered entry set, found or created by
     * {@see MediaIdentityRepository::lineForEntries()}: one episode, one track, or the combined set
     * a multi-episode file carries. Two copies of an episode are two such items.
     */
    public const string ENTRY = 'entry';

    /**
     * One file's own item, created by {@see MediaIdentityRepository::createMediaItem()} for
     * primary media whose entry could not be resolved: an unparsable episode, a track with no
     * number, or any media file in an unknown-type library. It is refined later by tags or by a
     * media server, and it never takes a companion.
     */
    public const string DEDICATED = 'dedicated';

    /**
     * One extra of a film, a trailer or a featurette, found or created by
     * {@see MediaIdentityRepository::findOrCreateExtraItem()} on its title and
     * `media_items.extra_key`. The key is what lets a returning extra find its item again, and
     * the extra's companions join it. See docs/MEDIA_IDENTITY.md.
     */
    public const string EXTRA = 'extra';

    /** @return list<string> Every value the column may hold. */
    public static function all(): array
    {
        return [self::TITLE, self::ENTRY, self::DEDICATED, self::EXTRA];
    }
}
