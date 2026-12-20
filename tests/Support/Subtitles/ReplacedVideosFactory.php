<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaProcessing\Subtitles\Inventory\ReplacedVideos;
use Tests\Support\Logging\SpyLogger;

/** The real {@see ReplacedVideos} over a test's library database, with MediaInfo History on. */
final class ReplacedVideosFactory
{
    public static function over(MainDatabase $database, Config $config): ReplacedVideos
    {
        $logger = new SpyLogger();
        $runners = new SqliteRunnerFactory();

        return new ReplacedVideos(
            new LiveFileFinder(new MediaFileRepository($database, $logger, $runners), new MediaFileEventRepository($database, $runners, $logger), $logger),
            new MediaInfoHistory(new MediaInfoSnapshotRepository($database, $runners, $logger), $config),
            new ResultHandler($logger),
        );
    }
}
