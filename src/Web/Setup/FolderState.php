<?php

declare(strict_types=1);

namespace App\Web\Setup;

/**
 * What this machine found at a folder a connection names, once its path mappings are applied.
 */
enum FolderState: string
{
    /** The folder exists here. */
    case Found = 'found';

    /** Nothing is at that path here, so the folder needs a path mapping. */
    case Missing = 'missing';

    /** The path did not answer in time, such as a share that is asleep. */
    case Silent = 'silent';
}
