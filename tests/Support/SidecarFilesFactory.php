<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Library\OwedSidecarMovesFactory;

/** A {@see SidecarFiles} for a test whose video is not on disk. */
final class SidecarFilesFactory
{
    /** Sidecar files whose folder listings hold no file, so a task finds no sidecar beside any video. */
    public static function findingNothing(): SidecarFiles
    {
        return new class (
            FileTransferFactory::sameDevice(),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FixedLongNameConfig::policy(),
            OwedSidecarMovesFactory::repository(),
        ) extends SidecarFiles {
            #[\Override]
            public function folderNames(string $directory): Result
            {
                return Result::successWithArray([]);
            }
        };
    }
}
