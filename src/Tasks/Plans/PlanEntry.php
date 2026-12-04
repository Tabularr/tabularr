<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * The identity shared by every plan entry: the durable `media_file_id` and its launch-time
 * on-disk path. A task-specific entry DTO, such as a rename entry or a track-edit entry,
 * carries one of these plus its own fields.
 *
 * It is a plain scalar value object with no dependencies, so it is constructed directly.
 */
final readonly class PlanEntry implements PlanEntryInterface
{
    public function __construct(
        public int    $mediaFileId,
        public string $path,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}
