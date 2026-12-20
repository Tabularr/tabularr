<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The null-object default used wherever a real publisher is not wired in.
 *
 * It lets LibraryScanner, MediaInfoService and ServarrSyncService call the publisher
 * unconditionally rather than scattering null checks.
 */
class NullRowUpdatePublisher implements RowUpdatePublisher
{
    #[\Override]
    public function publishFileScanning(int $mediaFileId): void
    {
        // no-op
    }

    #[\Override]
    public function publishFileUpdated(int $mediaFileId): void
    {
        // no-op
    }

    #[\Override]
    public function publishFileInserted(int $mediaFileId): void
    {
        // no-op
    }

    #[\Override]
    public function publishFilesInserted(array $mediaFileIds): void
    {
        // no-op
    }

    #[\Override]
    public function publishFileRemoved(int $mediaFileId, ?string $leftFolder = null): void
    {
        // no-op
    }

    #[\Override]
    public function queueStatus(int $mediaFileId, string $status): void
    {
        // no-op
    }

    #[\Override]
    public function flush(): void
    {
        // no-op
    }

    #[\Override]
    public function scanJobId(): string
    {
        // Nothing is published, so there is no topic for a child to join.
        return '';
    }
}
