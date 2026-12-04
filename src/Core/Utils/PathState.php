<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * What the filesystem says about one path: the six answers that need six different
 * sentences, where `is_dir()` alone gives one.
 *
 * It is an enum rather than three booleans because {@see PathReachability::diagnose()}
 * takes it as a closure. The real probe hits the disk, and a test has to pin an answer the
 * machine running it could never produce, since an unreadable folder cannot be arranged
 * portably and root can read one anyway.
 */
enum PathState
{
    /** Nothing is there. This is the usual case, and the one worth walking upwards from. */
    case Missing;

    /** Something is there, but it is not a directory. A library path naming a file. */
    case File;

    /** A directory this process may not read. Permissions, or the account the app runs as. */
    case UnreadableDirectory;

    /**
     * A directory macOS keeps this app out of until a person allows it under Privacy &
     * Security. The mode bits would let it in, and changing them changes nothing.
     */
    case PrivacyRefused;

    /** A directory this process can read. Not a failure at all. */
    case Directory;

    /**
     * The storage holding it answered with an error, such as a stale NFS handle. The folder
     * may still be there, and its share is what failed.
     */
    case Unanswered;
}
