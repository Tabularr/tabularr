<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * What an upload does with a file whose name is already in the destination folder.
 *
 * `Stop` is the default and refuses the whole upload before a byte is sent. The other two
 * are chosen in the upload dialog, and neither is ever implied.
 */
enum UploadConflictPolicy: string
{
    /** The upload is refused while any chosen name is already in the folder. */
    case Stop = 'stop';

    /** The upload overwrites the file already there. A folder is never replaced. */
    case Replace = 'replace';

    /** The upload lands under the next free numbered name, as in `Name (1).mkv`. */
    case KeepBoth = 'keep_both';

    /** The policy a request or a plan names, or `Stop` for anything else. */
    public static function fromInput(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Stop) : self::Stop;
    }
}
