<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Config\Config;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;

/**
 * The `mediainfo` command that reads one file as JSON at the level a scan reads at.
 *
 * `$program` stands in for mediainfo, such as a PHP script a test runs, and is always
 * available. PHP-DI does not inject an optional parameter, so the app runs the mediainfo
 * {@see ToolPathResolver} finds.
 */
final class MediaInfoReadCommand
{
    public function __construct(
        private readonly ToolPathResolver $toolPaths,
        private readonly ToolAvailability $toolAvailability,
        private readonly Config $config,
        private readonly ?CommandLine $program = null,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * What stands in for mediainfo's answer about a file it was not given, or that ended it: a
     * General track and nothing else, as it answers for a file it cannot read. The caller then
     * asks ffprobe, which opens no other file, and records the file as unreadable when it cannot
     * read it either.
     */
    public const string NOTHING_READ = '{"media":{"track":[{"@type":"General"}]}}';

    private readonly HostPlatform $platform;

    /** Why mediainfo is not to be given `$filePath`, as {@see MediaFileReferences} decides, or null. */
    public function refusal(string $filePath): ?string
    {
        return MediaFileReferences::reasonOn($this->platform, $filePath);
    }

    /** The level a scan's read started now uses, read from the setting each time it is asked. */
    public function parseSpeed(): MediaInfoParseSpeed
    {
        return DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING))->scanSpeed();
    }

    /**
     * The command that reads `$filePath` at `$parseSpeed`. Spawned through
     * {@see CommandLine::spawnArgv()}, a Windows path past MAX_PATH reaches mediainfo in the
     * spelling it opens.
     */
    public function forFile(string $filePath, MediaInfoParseSpeed $parseSpeed): CommandLine
    {
        $program = $this->program ?? $this->toolPaths->commandLine(ExternalTool::MediaInfo);

        return $program->with('--Output=JSON', ...$parseSpeed->arguments())->with($filePath);
    }

    /** Why mediainfo cannot run at all, or null when it can. */
    public function unavailable(): ?string
    {
        if ($this->program !== null || $this->toolAvailability->isAvailable(ExternalTool::MediaInfo)) {
            return null;
        }

        return $this->toolAvailability->unavailableMessage(ExternalTool::MediaInfo);
    }
}
