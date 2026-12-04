<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Auth\ApiToken;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Logging\BootError;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\Scheduling\Models\Schedule;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Logging\SpyLogger;

/** Stored value readers report corrupt JSON before returning their documented display fallbacks. */
final class StoredJsonFailureTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use PinsATemporaryDataRoot;

    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        BootError::setStderrSink(function (string $line): void {
            $this->lines[] = $line;
        });
    }

    protected function tearDown(): void
    {
        BootError::setStderrSink(null);
        $this->unpinTemporaryDataRoot();
    }

    /** @return iterable<string, array{\Closure(ResultHandler, ?string &): mixed, mixed, LogLevel}> */
    public static function readers(): iterable
    {
        yield 'RowCast JSON map' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => RowCast::jsonToMap('{broken', $jsonProblem), [], LogLevel::Warning];
        yield 'OwedRefresh library IDs' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => OwedRefresh::decodeLibraryIds('{broken', $jsonProblem), [], LogLevel::Warning];
        yield 'StageSnapshot progress' => [static fn(ResultHandler $handler, ?string &$jsonProblem): bool => StageSnapshot::fromJson('{broken', $jsonProblem)->isEmpty(), true, LogLevel::Debug];
        yield 'MediaManagerFileRecord languages' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(MediaManagerFileRecord::fromRow(['languages_json' => '{broken']), $handler)->languages, [], LogLevel::Warning];
        yield 'Schedule paths' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(Schedule::fromRow(['target_paths_json' => '{broken']), $handler)->targetPaths, [], LogLevel::Warning];
        yield 'FileReport details' => [static fn(ResultHandler $handler, ?string &$jsonProblem): ?FileReport => FileReport::fromJson('{broken', $jsonProblem), null, LogLevel::Warning];
        yield 'TaskPreset options' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(TaskPreset::fromRow(['options_json' => '{broken']), $handler)->options, [], LogLevel::Warning];
        yield 'TaskJob options' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(TaskJob::fromRow(['options_json' => '{broken']), $handler)->options, [], LogLevel::Warning];
        yield 'TaskJob paths' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(TaskJob::fromRow(['target_paths_json' => '{broken']), $handler)->targetPaths, [], LogLevel::Warning];
        yield 'TaskJob columns' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(TaskJob::fromRow(['result_columns_json' => '{broken']), $handler)->resultColumns, [], LogLevel::Warning];
        yield 'TaskJob result snapshot' => [static fn(ResultHandler $handler, ?string &$jsonProblem): ?\App\Tasks\Execution\Models\TaskResultSnapshot => self::readModel(TaskJob::fromRow(['result_snapshot_json' => '{broken']), $handler)->resultSnapshot, null, LogLevel::Warning];
        yield 'TaskJob preset names' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(TaskJob::fromRow(['preset_names_json' => '{broken']), $handler)->presetNames, [], LogLevel::Warning];
        yield 'ReleaseFacts overrides' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(\App\Library\Release\ReleaseFacts::fromRow(['overrides_json' => '{broken']), $handler)->overrides, [], LogLevel::Warning];
        yield 'TitleTagRule conditions' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => self::readModel(\App\Library\TitleTags\Models\TitleTagRule::fromRow(['config_json' => '{broken']), $handler)->conditions, [], LogLevel::Warning];
        yield 'TagViewDefinitionRow policy' => [static fn(ResultHandler $handler, ?string &$jsonProblem): string => self::readModel(\App\Web\Query\TagViewDefinitionRow::fromRow(['kind' => 'policy', 'config_json' => '{broken']), $handler)->policyType, '', LogLevel::Warning];
        yield 'StagedOutput files' => [static fn(ResultHandler $handler, ?string &$jsonProblem): array => \App\Tasks\Staging\StagedOutput::filesFromJson('{broken', $jsonProblem), [], LogLevel::Warning];
        yield 'TagFilterText join filters' => [static function (ResultHandler $handler, ?string &$jsonProblem): string {
            $group = \App\Library\TitleTags\Models\TagGroup::fromRow(['id' => 812, 'join_filters_json' => '{broken']);
            $result = \App\Library\TitleTags\TagGroupService::joinFilters($group)->log($handler, __METHOD__);
            self::assertTrue($result->isSuccess());
            return \App\Web\Presenters\TagFilterText::anyHtml($result->getValue());
        }, '', LogLevel::Warning];
        yield 'EmbeddedTextManifest' => [static fn(ResultHandler $handler, ?string &$jsonProblem): ?EmbeddedTextManifest => EmbeddedTextManifest::fromJson('{broken', new EmbeddedTextKey(1, 2, 3), $jsonProblem), null, LogLevel::Debug];
    }

    /** @param \Closure(ResultHandler, ?string &): mixed $read */
    #[DataProvider('readers')]
    public function testMalformedStoredJsonIsReportedBeforeTheFallback(\Closure $read, mixed $expected, LogLevel $level): void
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        self::assertSame($expected, $read($handler, $problem));
        if ($problem !== null) {
            self::assertIsString($problem);
            Result::success($problem, $level)->log($handler, __METHOD__);
        }
        $messages = $logger->messagesAt($level);
        self::assertCount(1, $messages);
        self::assertStringContainsString('Syntax error', $messages[0]);
        self::assertStringNotContainsString('{broken', $messages[0]);
        self::assertSame([], $this->lines);
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function readModel(Result $result, ResultHandler $handler): mixed
    {
        $result->log($handler, __METHOD__);
        self::assertTrue($result->isSuccess());
        return $result->getValue();
    }

    /** ApiTokenRepository reports undecodable mappings once per token, so the model itself stays quiet. */
    public function testMalformedApiTokenMappingsLeaveTheReportToTheRepository(): void
    {
        self::assertSame([], ApiToken::fromRow(['path_mappings_json' => '{broken'])->pathMappings);
        self::assertSame([], $this->lines);
    }

    public function testMalformedDirectoryMeasurementIsReportedAndReadsAsMissing(): void
    {
        $path = \App\Core\Diagnostics\DirectorySizeReport::path();
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, '{broken');
        self::assertNull((new \App\Core\Diagnostics\DirectorySizeReport())->read($jsonProblem));
        self::assertNotNull($jsonProblem);
        self::assertStringContainsString('Syntax error', $jsonProblem);
        self::assertSame([], $this->lines);
    }

    public function testMalformedToolMarkerIsReportedAndHasNoVersion(): void
    {
        $package = \App\Tools\Provisioning\ToolPackage::Ffmpeg;
        $path = \App\Tools\Provisioning\ManagedToolPaths::markerPath($package);
        mkdir(dirname($path), 0775, true);
        file_put_contents($path, '{broken');
        self::assertNull(\App\Tools\Provisioning\ToolInstallMarker::version($package, $jsonProblem));
        self::assertNotNull($jsonProblem);
        self::assertStringContainsString('Syntax error', $jsonProblem);
        self::assertSame([], $this->lines);
    }

    public function testMalformedExtractionRecordsAreReportedButMissingRecordsAreExpected(): void
    {
        $store = new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore();
        $key = new EmbeddedTextKey(1, 2, 3);
        self::assertNull($store->readRequest($key, $jsonProblem));
        self::assertNull($store->readFailure($key, $jsonProblem));
        self::assertSame([], $this->lines);
        mkdir($store->entryDirectory($key), 0775, true);
        file_put_contents($store->entryDirectory($key) . '/request.json', '{broken');
        file_put_contents($store->entryDirectory($key) . '/failure.json', '{broken');
        self::assertNull($store->readRequest($key, $jsonProblem));
        self::assertNotNull($jsonProblem);
        self::assertStringContainsString('Syntax error', $jsonProblem);
        self::assertNull($store->readFailure($key, $jsonProblem));
        self::assertNotNull($jsonProblem);
        self::assertStringContainsString('Syntax error', $jsonProblem);
        self::assertSame([], $this->lines);
    }


    public function testMalformedNamedColorPaletteIsReportedAndHasNoColors(): void
    {
        $parse = new \ReflectionMethod(\App\Core\Utils\CssNamedColor::class, 'parsePalette');
        self::assertSame([], $parse->invoke(null, '{broken'));
        self::assertCount(1, $this->lines);
        self::assertStringContainsString('Syntax error', $this->lines[0]);
        self::assertSame(['red' => '#ff0000'], $parse->invoke(null, '{"red":"#ff0000","bad":42}'));
    }

}
