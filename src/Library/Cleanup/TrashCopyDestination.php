<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * Where a copy of a file goes in the trash, and whether an identical copy is already there.
 *
 * {@see TrashPathProvider::getTrashVariantFileReusing()} answers with one. A copy that is
 * already there was made by an earlier run that stopped before it changed the file, so the
 * caller copies nothing and records that copy as its own.
 */
final readonly class TrashCopyDestination
{
    public function __construct(
        public string $path,
        public bool $alreadyThere,
    ) {}
}
