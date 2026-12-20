<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\LedgeredOutputTempPaths;

/** Builds the real installer with fixed output names and a real transfer engine. */
trait ProvidesTaskFileInstaller
{
    use GuardsTemporaryTransfers;

    /** Keeps naming and external metadata outside a task's transfer tests. */
    private function taskFileInstaller(string $destination, string $trashPath, RunOptions $options, FileTransfer $transfer, LedgeredOutputTempPaths $temps): FileInstaller
    {
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturn(Result::successWithString($trashPath));
        $editor = self::createStub(VersionTagEditor::class);
        $editor->method('getNewVersionPath')->willReturn($destination);
        $style = self::createStub(VersionTagStyleFactory::class);
        $style->method('fromConfig')->willReturn(new VersionTagStyle(false, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));
        $logger = self::createStub(LoggerInterface::class);

        $sidecars = self::createStub(SidecarFiles::class);
        $sidecars->method('renameWith')->willReturn(Result::successWithArray([]));
        $sidecars->method('writeDown')->willReturn(Result::successWithInt(0));
        $installer = new FileInstaller($sidecars, $trash, $editor, $style, $options, $logger, new ResultHandler($logger), $transfer, $temps, FixedLongNameConfig::policy(), self::createStub(HlsSessionStopper::class));

        return $this->temporaryInstaller($installer, $destination, $trashPath);
    }
}
