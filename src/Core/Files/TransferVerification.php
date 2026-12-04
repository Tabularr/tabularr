<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What {@see FileTransfer} checked after the bytes landed.
 *
 * The cost is proportional to the bytes the engine moved rather than to the task. A rename
 * moved none and is verified by its own atomicity, and a stream copy already read every
 * byte, so hashing the source as it streams past is free. Only the destination re-read has
 * a price, capped at a handful of sampled windows unless the user turned the full hash on.
 */
enum TransferVerification: string
{
    /** A rename. The directory entry moved atomically, so there is nothing to compare. */
    case None = 'none';

    /** Source size stable, destination size equal, and the sampled windows match. */
    case SizeAndWindows = 'size+windows';

    /** Everything `SizeAndWindows` checks, plus a full hash of both sides. */
    case FullHash = 'full-hash';

    /** A write. The staging file holds every byte the app handed over before it is renamed. */
    case Size = 'size';
}
