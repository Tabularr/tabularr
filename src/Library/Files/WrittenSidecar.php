<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * A file a run wrote beside a library file, such as a `.plexmatch` or an NFO file, as the run's
 * `sidecar_written` event in {@see MediaFileEventRepository} recorded it: the name it gave the
 * file, the whole path it wrote, and when. `stamp` is the file's time and size right after the
 * write, and null in a record from before runs kept it.
 */
final readonly class WrittenSidecar
{
    public function __construct(
        public string $name,
        public string $path,
        public string $createdAt,
        public ?WrittenStamp $stamp = null,
    ) {}
}
