<?php

declare(strict_types=1);

namespace App\Library\Restore;

/**
 * Where a soft-deleted version's bytes are, and how well that is known.
 *
 * `recorded` distinguishes the two ways {@see TrashSourceResolver} answers. True means the row
 * carries `media_files.trashed_path` and the file was found at the path the app wrote when it
 * trashed it, which is unambiguous. False means nothing was recorded, because the row was
 * trashed before that column existed, so the path came from a basename search of the currently
 * configured trash directory. That match is best-effort, missing without a symptom when
 * `trash_dir` has been re-pointed since, and ambiguous when two titles hold a same-named file.
 * The UI says so rather than presenting a guess as a fact.
 */
final readonly class RestoreSource
{
    public function __construct(
        public string $path,
        public bool   $recorded,
    ) {}
}
