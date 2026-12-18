<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerWait;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use Override;
use Tests\Support\Files\FixedHeldFileProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * Builds a {@see MediaInfoService} over the database in a folder with no test double, so a test
 * and a child process it starts and kills read and write the same database the same way. Its
 * reads run a stand-in mediainfo that prints {@see ANSWER} for every file after `$pauseMicroseconds`.
 */
final class WritesTogetherServiceFactory
{
    /** A General track and a video track, which the parser makes a record with content of. */
    public const string ANSWER = '{"creatingLibrary":{"name":"MediaInfoLib","version":"24.01"},"media":{"@ref":"x","track":['
        . '{"@type":"General","VideoCount":"1","Format":"Matroska","Duration":"1.000"},'
        . '{"@type":"Video","Format":"AVC","Width":"320","Height":"240"}]}}';

    public static function database(string $folder): MainDatabase
    {
        return new MainDatabase(new SystemMonotonicClock(), self::config($folder), new SpyLogger());
    }

    public static function service(MainDatabase $database, string $folder, MonotonicClock $clock, int $pauseMicroseconds = 0): MediaInfoService
    {
        $logger = new SpyLogger();
        $config = self::config($folder);
        $exclusions = new class extends ScanExclusionPolicyFactory {
            public function __construct() {}

            #[Override]
            public function current(): ScanExclusionPolicy
            {
                return ScanExclusionPolicy::none();
            }
        };
        $ffprobe = new class extends FfprobeFallbackProber {
            public function __construct() {}

            /** @return Result<MediaInfoRecord> */
            #[Override]
            public function probe(string $filePath, int $mediaFileId, int $sourceMtime, int $sourceSize): Result
            {
                return Result::runtimeFailure('no ffprobe here');
            }
        };
        $commands = new class extends CommandRunner {
            public function __construct() {}
        };
        $code = ($pauseMicroseconds > 0 ? 'usleep(' . $pauseMicroseconds . '); ' : '') . 'echo ' . var_export(self::ANSWER, true) . ';';

        return new MediaInfoService(
            $clock,
            $config,
            $logger,
            new ResultHandler($logger),
            new MediaInfoRepository($database, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), $exclusions),
            new MediaInfoJsonParser($logger, new LanguageUtils(), new MusicTagNormalizer()),
            $commands,
            MediaInfoReadPoolFactory::reading($config, $logger, MediaInfoReadPoolFactory::php($code)),
            ToolPaths::offPath(),
            $ffprobe,
            $exclusions,
            new PathAnswerWait(new InProcessPathAnswerProbe(), $logger),
            new FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off($commands),
        );
    }

    /** The settings of a run with two reads at once and its database in `$folder`. */
    private static function config(string $folder): Config
    {
        return new class ($folder) extends Config {
            public function __construct(private readonly string $folder) {}

            #[Override]
            public function getDbDir(): string
            {
                return $this->folder;
            }

            #[Override]
            public function runOptions(): \App\Config\Cli\RunOptions
            {
                return new \App\Config\Cli\RunOptions([]);
            }

            #[Override]
            public function getLibraryCacheSizeMb(): int
            {
                return 8;
            }

            #[Override]
            public function getMediaInfoWorkers(): int
            {
                return 2;
            }

            #[Override]
            public function settingString(string $key): string
            {
                return '';
            }
        };
    }
}
