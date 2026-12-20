<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\HardLinkPolicy;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\Streaming\HlsSessionStopper;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Config\FixedSettingsConfig;
use Tests\Support\Files\FixedWritePolicy;

/** Builds a {@see HardLinkGuard} for a test, with or without a policy that reaches real links. */
trait BuildsHardLinkGuard
{
    /**
     * A guard for a test whose files each have one name, so it takes the plain path and never
     * reads the policy or asks the installer for a copy.
     */
    private function unlinkedFileGuard(): HardLinkGuard
    {
        $logger = self::createStub(LoggerInterface::class);

        return new HardLinkGuard(new FixedSettingsConfig(), self::createStub(FileInstaller::class), FixedWritePolicy::readAndWrite(), $logger, new ResultHandler($logger));
    }

    /** A guard whose write policy refuses every edit in place with `$message`, as it does a link to outside every library. */
    private function outsideLibrariesGuard(string $message): HardLinkGuard
    {
        $logger = self::createStub(LoggerInterface::class);
        $policy = self::createStub(WritePolicy::class);
        $policy->method('inPlaceVerdictFor')->willReturn(WriteVerdict::refused(WriteRefusal::OutsideLibraries, $message));

        return new HardLinkGuard(new FixedSettingsConfig(), self::createStub(FileInstaller::class), $policy, $logger, new ResultHandler($logger));
    }

    /**
     * A guard that applies the policy to real files, copying through a real installer whose
     * output temp paths sit under `$tempDir`, which must exist.
     */
    private function hardLinkGuard(HardLinkPolicy $policy, string $tempDir): HardLinkGuard
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn($policy->value);
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $installer = new FileInstaller(
            self::createStub(SidecarFiles::class),
            self::createStub(TrashPathProvider::class),
            self::createStub(VersionTagEditor::class),
            self::createStub(VersionTagStyleFactory::class),
            self::createStub(RunOptions::class),
            $logger,
            $handler,
            FileTransferFactory::sameDevice(),
            OutputTempPaths::under($tempDir),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );

        return new HardLinkGuard($config, $installer, FixedWritePolicy::readAndWrite(), $logger, $handler);
    }
}
