<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * Whose directory a {@see WriteProbeResult} is about.
 *
 * The two kinds are measured at different times and read by different checks, and one table
 * holds both, so the row says which it is. An app directory is probed at every boot, because
 * it is local by construction on a packaged install and a probe there is one small file. A
 * library root is a share whose server may be off, so it is probed where the app is already
 * allowed to be slow.
 */
enum WriteProbeKind: string
{
    /** A directory the app owns, from {@see AppDirectories}. */
    case App = 'app';

    /** A library root, which holds the user's media. */
    case Library = 'library';
}
