<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The canonical constants for `media_items.kind`, which says what a line of versions holds.
 *
 * Each physical file has its own line of versions, a `media_items` row, and the line links the
 * identities the file holds: the episodes or tracks through `media_entry_items`, a film's extra
 * through `media_title_extra_id`, and a film, which is the title itself, through no link at all. The
 * kind says only what the file is, a video or audio file, a side file, or a film's extra, so a reader
 * that asks which identity a line holds asks its links, and {@see SameIdentitySql} is that reader.
 *
 * A new call site references these constants rather than a string literal. The word `kind` also
 * names a column on `media_titles`, holding movie, series or album, and the two vocabularies are
 * unrelated.
 */
final class MediaItemKind
{
    /**
     * The line of one video or audio file: an episode's, a track's, or a film's, by its links, or of
     * a file nothing identified yet, which has no link on a title that is no film. Two copies of an
     * episode or a film are two such lines.
     */
    public const string MEDIA = 'media';

    /**
     * The line of one side file, a subtitle, an NFO file, a poster, or a cue sheet. It names the
     * line of the video its name belongs to in `video_item_id`, whose links and extra it holds as
     * well, which triggers keep in step, or holds the identities its name gives where it names no
     * one video, as a subtitle named for an episode of which two copies are on the disk does. See
     * docs/MEDIA_IDENTITY.md "A side file has a line of its own".
     */
    public const string COMPANION = 'companion';

    /**
     * The line of one copy of a film's extra, a trailer or a featurette, found or created by
     * {@see MediaIdentityRepository::lineForExtra()}. The extra itself is a row of
     * `media_title_extras`, keyed by its title and `extra_key`, which the line names, so two
     * copies of a trailer are two lines of one extra, and a returning extra finds its extra again
     * by the key. See docs/MEDIA_IDENTITY.md "Film extras".
     */
    public const string EXTRA = 'extra';

    /**
     * The condition that the line aliased `$line` holds its episodes, tracks, or extra on the disk: a
     * line of a video or audio file, or of a side file that names its video. The line of a side file
     * that names no one video holds what its name gives for its History and the guard, but a subtitle
     * alone is no episode on the disk, so a reader that asks whether an episode has a file, or counts
     * the files that hold it, reads the lines this condition keeps.
     */
    public static function holdsItsEntriesSql(string $line): string
    {
        return "({$line}.kind <> '" . self::COMPANION . "' OR {$line}.video_item_id IS NOT NULL)";
    }

    /** @return list<string> Every value the column may hold. */
    public static function all(): array
    {
        return [self::MEDIA, self::COMPANION, self::EXTRA];
    }
}
