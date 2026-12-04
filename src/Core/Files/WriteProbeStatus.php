<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a {@see DirectoryWriteProbe} saw when it tried to write into a directory.
 *
 * The four cases are distinct answers rather than degrees of one. {@see self::Writable} and
 * {@see self::NotWritable} are measurements, {@see self::Missing} is a different fault with a
 * different fix, and {@see self::Unknown} says the probe never ran, which is not the same as
 * saying it failed.
 */
enum WriteProbeStatus: string
{
    /** The probe wrote bytes, read the same bytes back, and removed the file. */
    case Writable = 'writable';

    /** A step of the probe failed, and the detail carries the operating system's reason. */
    case NotWritable = 'not_writable';

    /** The directory is not there, so there was nothing to write into. */
    case Missing = 'missing';

    /**
     * The write and the read back worked, but the file belongs to another account, which an
     * NFS export that squashes clients does. PHP refuses its session files there.
     */
    case NotOwned = 'not_owned';

    /**
     * The caller abandoned the probe before it ran.
     *
     * A library root behind {@see UnreachableRootGuard} is the case this exists for: the
     * guard has already decided the root answers too late to touch, and recording the skip
     * lets a page say "not checked" rather than "writable".
     */
    case Unknown = 'unknown';
}
