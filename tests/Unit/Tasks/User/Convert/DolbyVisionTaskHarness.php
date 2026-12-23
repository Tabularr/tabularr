<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\Result;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\DolbyVision\DolbyVisionRewriter;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\TestCase;

/**
 * What the tests of the two Dolby Vision tasks share: the MediaInfo of a file before and after,
 * a run's master options, and a record of what was installed.
 */
abstract class DolbyVisionTaskHarness extends TestCase
{
    /** @var list<string> The outputs the task handed to the installer. */
    protected array $installed = [];

    /** @var Result<never>|null What MediaInfo answers for an output it does not read, or null for a file it cannot read. */
    protected ?Result $unread = null;

    protected static function video(string $format, ?string $hdr, ?string $profile = null, ?string $settings = null, ?string $compatibility = null, int $trackId = 1, ?int $frames = 72, ?string $transfer = 'PQ'): MediaInfoVideo
    {
        return new MediaInfoVideo(
            trackId: $trackId,
            format: $format,
            hdrFormat: $hdr,
            hdrFormatCompatibility: $compatibility,
            hdrFormatProfile: $profile,
            hdrFormatSettings: $settings,
            frameCount: $frames,
            transferCharacteristics: $transfer,
        );
    }

    protected static function profile7(): MediaInfoVideo
    {
        return self::video('HEVC', 'Dolby Vision / SMPTE ST 2086', 'dvhe.07 / ', 'BL+EL+RPU / ', 'Blu-ray / HDR10');
    }

    protected static function profile81(): MediaInfoVideo
    {
        return self::video('HEVC', 'Dolby Vision / SMPTE ST 2086', 'dvhe.08 / ', 'BL+RPU / ', 'HDR10 / HDR10');
    }

    protected function mediaInfo(MediaInfoVideo $before, ?MediaInfoVideo $after): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject(new MediaInfoRecord(videoTracks: [$before])));
        $service->method('getMediaInfoForPathInMemory')->willReturn(
            $after === null ? $this->unread ?? Result::commandFailure('Unread') : Result::successWithObject(new MediaInfoRecord(videoTracks: [$after])),
        );

        return $service;
    }

    protected function config(bool $dryRun, string $finishedOutput = 'wait-when-unsure'): Config
    {
        $config = self::createStub(Config::class);
        $options = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($options);
        $options->method('isDryRun')->willReturn($dryRun);
        $options->method('isIgnoreErrors')->willReturn(false);
        $options->method('getFinishedOutputValue')->willReturn($finishedOutput);

        return $config;
    }

    protected function installer(): FileInstaller
    {
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installNewVersion')->willReturnCallback(function (mixed $file, string $temp): Result {
            $this->installed[] = $temp;

            return Result::success();
        });

        return $installer;
    }

    /**
     * @param Result<\App\MediaProcessing\DolbyVision\RewrittenVideo>|null $convert
     * @param Result<\App\MediaProcessing\DolbyVision\RewrittenVideo>|null $remove
     */
    protected function rewriter(?Result $convert = null, ?Result $remove = null, bool $fullLayer = false, bool $av1Filter = true): DolbyVisionRewriter
    {
        $rewriter = self::createStub(DolbyVisionRewriter::class);
        $rewriter->method('hasDoviRpuFilter')->willReturn($av1Filter);
        $rewriter->method('readLayers')->willReturn(Result::successWithObject(new \App\MediaProcessing\DolbyVision\DoviToolSummary(120, 7, $fullLayer)));
        if ($convert !== null) {
            $rewriter->method('convertToProfile81')->willReturn($convert);
        }
        if ($remove !== null) {
            $rewriter->method('remove')->willReturn($remove);
        }

        return $rewriter;
    }
}
