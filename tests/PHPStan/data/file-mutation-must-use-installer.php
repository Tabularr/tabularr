<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Stand-in for App\MediaProcessing\Pipeline\Utils\FileUtils. Owns the low-level install swap.
 */
class FakeFileUtils
{
    public function installNewVersion(string $orig, string $temp, string $trash, string $newVersion): bool
    {
        return true;
    }

    public function placeNewVersion(string $orig, string $temp, string $newVersion): bool
    {
        return true;
    }

    public function renameAssociatedFiles(string $newPath): void
    {
    }
}

/**
 * Stand-in for App\MediaProcessing\Metadata\VersionTagEditor. Owns the
 * version-tag bump path.
 */
class FakeFilenameBracketEditor
{
    public function getNewVersionPath(string $realPath): string
    {
        return $realPath;
    }
}

/**
 * Stand-in for the sanctioned choke point. Its own installNewVersion() has the
 * SAME method name as FileUtils' but a different receiver. Calling it must never
 * be flagged.
 */
class FakeFileInstaller
{
    public function __construct(
        private readonly FakeFileUtils $fileUtils,
        private readonly FakeFilenameBracketEditor $filenameBracketEditor,
    ) {
    }

    public function installNewVersion(string $temp): bool
    {
        // Allowed: the choke point is the one place that may call the primitives.
        $newVersion = $this->filenameBracketEditor->getNewVersionPath('/lib/a.mkv');
        return $this->fileUtils->installNewVersion('/lib/a.mkv', $temp, '/trash/a.mkv', $newVersion);
    }

    public function placeJoined(string $temp): bool
    {
        // Allowed: placing a new version beside the original is an install too.
        return $this->fileUtils->placeNewVersion('/lib/a.mkv', $temp, '/lib/a [joined].mkv');
    }
}

/**
 * Flagged: a processor calling the low-level primitives directly.
 */
class BadProcessor
{
    public function __construct(
        private readonly FakeFileUtils $fileUtils,
        private readonly FakeFilenameBracketEditor $filenameBracketEditor,
    ) {
    }

    public function finalize(): void
    {
        $newVersion = $this->filenameBracketEditor->getNewVersionPath('/lib/a.mkv');       // flagged
        $this->fileUtils->installNewVersion('/lib/a.mkv', '/tmp/a', '/trash/a', $newVersion); // flagged
        $this->fileUtils->placeNewVersion('/lib/a.mkv', '/tmp/a', $newVersion);                 // flagged
    }
}

/**
 * NOT flagged: a task that routes through the installer (same method name, but the
 * receiver is FileInstaller, not FileUtils).
 */
class GoodProcessor
{
    public function __construct(
        private readonly FakeFileInstaller $fileInstaller,
    ) {
    }

    public function finalize(): void
    {
        $this->fileInstaller->installNewVersion('/tmp/a');
    }
}
