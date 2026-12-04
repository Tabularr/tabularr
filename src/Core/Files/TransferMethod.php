<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * How {@see FileTransfer} actually moved the bytes.
 *
 * A `Rename` moved no bytes and is atomic, while a `StreamCopy` read and wrote every byte
 * and had to be verified. An install that reports `StreamCopy` says the temp location and
 * the media are on different filesystems, which is the slow path. A `Write` put bytes the app
 * produced into a staging file beside the destination and renamed it into place.
 */
enum TransferMethod: string
{
    case Rename = 'rename';
    case StreamCopy = 'stream-copy';
    case Write = 'write';
}
