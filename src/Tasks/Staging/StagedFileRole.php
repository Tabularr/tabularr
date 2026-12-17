<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

/**
 * What one staged file becomes when the user accepts it.
 */
enum StagedFileRole: string
{
    /** The new version of the original, installed over it through `FileInstaller`. */
    case Replacement = 'replacement';

    /** A rewritten file installed at its original path. */
    case InPlace = 'in_place';

    /**
     * A new file beside the original under a name of its own, such as a cover script beside its
     * subtitle, which Accept installs through `FileInstaller::installBeside()`, sending a file
     * already at that name to the trash. The entry's source size and modified time are those of
     * the file at that name when the output was staged, and none when the name was free, so Accept
     * refuses a name that changed since, because it replaces only what was there.
     */
    case Beside = 'beside';

    /** One of several new files cut from the original. */
    case Part = 'part';

    /**
     * The new version of the original under another name, which is how a title's joined parts
     * replace part 1.
     */
    case Joined = 'joined';

    /** A new file beside the joined one, such as the parts' joined subtitle. */
    case JoinedSidecar = 'joined_sidecar';

    /**
     * A part's own subtitle, cut from the original's subtitle at the part's stretch, which is
     * placed beside the part as a part is and is no part of the timeline.
     */
    case PartSidecar = 'part_sidecar';

    /**
     * The original itself, which moves to its archive once the parts are in place. Its
     * current path is the original's live path, not a temp file. A join archives each later
     * part and each part's subtitles this way.
     */
    case Archive = 'archive';

    /**
     * Part 1 of a join, which moves to its trash path last, once the joined file, the other parts,
     * and the files named after part 1 are in their places. Its row then follows the joined file,
     * which is part 1's new version, so it is not archived as {@see Archive} is. Its current path
     * is part 1's live path, and it keeps part 1's size and modified time.
     */
    case ReplacedPart = 'replaced_part';

    /**
     * A file named after part 1 of a join, such as its NFO file or its thumbnail, which takes the
     * joined file's name before part 1 goes to the trash. Its current path is its name now, and its
     * final path the name after the joined file, so Reject can give it its old name back.
     */
    case FollowingSidecar = 'following_sidecar';

    /** Whether the entry takes the original's place, as its next version. */
    public function replaces(): bool
    {
        return in_array($this, [self::Replacement, self::InPlace, self::Joined], true);
    }

    /** Whether the entry's current path is an output temp file the user decision holds. */
    public function holdsTemp(): bool
    {
        return !in_array($this, [self::Archive, self::ReplacedPart, self::FollowingSidecar], true);
    }
}
