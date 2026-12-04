<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

/**
 * What {@see MediaLocationConfigRewrite} made of config.json: the rewritten document, the
 * library paths it moved, every other change, and the names of disabled connections that
 * gained or changed a mapping nothing can test yet.
 */
final readonly class MediaLocationConfigChanges
{
    /**
     * @param array<string, mixed> $document
     * @param list<string> $movedLibraryPaths the new spelling of each moved library or work folder path
     * @param list<MediaLocationSettingChange> $changes
     * @param list<string> $disabledConnections
     */
    public function __construct(
        public array $document,
        public array $movedLibraryPaths,
        public array $changes,
        public array $disabledConnections,
    ) {}

    /** @return list<string> each change as its sentence, in order */
    public function sentences(): array
    {
        return array_map(static fn(MediaLocationSettingChange $change): string => $change->sentence(), $this->changes);
    }
}
