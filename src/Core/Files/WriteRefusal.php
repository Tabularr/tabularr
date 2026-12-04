<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Why {@see WritePolicy} refused a write to a path outside the app's own directories.
 *
 * The case is what code branches on and the sentence a {@see WriteVerdict} carries is what
 * a person reads, so a caller never rebuilds the wording from the case.
 */
enum WriteRefusal: string
{
    /** The general "Library Access" setting is "Read Only", so every library is. */
    case GlobalReadOnly = 'global_read_only';

    /** The library path that owns this path carries its own "Read Only" access. */
    case LibraryReadOnly = 'library_read_only';

    /**
     * A write probe of the owning library path failed, so the app is treated as unable to
     * write there until a probe succeeds.
     *
     * It is a measurement rather than a choice, which is what separates it from
     * {@see self::LibraryReadOnly}. The user did not ask for this and there is something to
     * fix, so the sentence names the reason the filesystem gave and offers both ways out.
     */
    case LibraryNotWritable = 'library_not_writable';

    /**
     * The path is one of the files that decide what the install runs, such as config.json or the
     * tasks folder, which only a person at the server changes. No setting allows it.
     */
    case AppFiles = 'app_files';

    /**
     * An edit in place would land outside every library and work folder, usually because the
     * library holds a link to a file elsewhere. Only {@see WritePolicy::inPlaceVerdictFor()}
     * gives it, because a move or a replacement changes the link and leaves its target alone.
     */
    case OutsideLibraries = 'outside_libraries';
}
