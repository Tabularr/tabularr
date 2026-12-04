<?php

declare(strict_types=1);

namespace App\Library\Services;

/**
 * Where the entries of a library write come from, which decides what a held removal refuses.
 *
 * See {@see LibraryConfigSyncService::heldRefusal()}.
 */
enum LibraryWriteOrigin
{
    /** The tables, which the Libraries page lists. It writes over config.json's own libraries. */
    case Tables;

    /** config.json. It takes out of the tables what config.json does not name. */
    case ConfigFile;

    /** A restored backup, or a person's answer to a held removal. It is never refused. */
    case Settled;
}
