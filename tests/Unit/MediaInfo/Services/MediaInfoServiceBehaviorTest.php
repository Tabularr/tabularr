<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\HeldFileProbe;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\NativeHeldFileProbe;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\MediaInfo\Worker\MediaInfoReadPool;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Files\FixedHeldFileProbe;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Files\WindowsFileHold;
use Tests\Support\Files\WindowsReadDeny;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** Replays probe output through the service and checks storage and failure outcomes. */
final class MediaInfoServiceBehaviorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;
    private string $output;
    private int $commandCalls = 0;
    private int $fallbackCalls = 0;
    private bool $tracked = true;
    private bool $hasTracks = false;
    private bool $timedOut = false;
    private SpyLogger $spy;
    /** @var Result<MediaInfoGeneral|null> */
    private Result $cached;
    /** @var Result<mixed> */
    private Result $commandResult;
    /** @var Result<mixed> */
    private Result $writeResult;
    /** @var Result<MediaInfoRecord|null>|null */
    private ?Result $fetchResult = null;
    /** @var Result<MediaInfoRecord> */
    private Result $fallbackResult;
    /** @var list<MediaInfoRecord> */
    private array $writes = [];
    private MediaInfoRepository $repository;

    /** @var list<int> The files marked as ones a detailed read failed on. */
    private array $markedUnreadable = [];
    private SqliteConnection $db;
    /** The folder probe the service waits on after a timed-out read. */
    private PathAnswerProbe $probe;
    /** The service's clock, or the system's when null. */
    private ?MonotonicClock $clock = null;
    /** Which files another program holds open without sharing reads. */
    private HeldFileProbe $heldFiles;
    /**
     * Reads answered in turn before `$commandResult` applies, each with whether it timed out.
     *
     * @var list<array{Result<mixed>, bool}>
     */
    private array $reads = [];

    /** Runs at each read the runner answers, before it answers. */
    private ?\Closure $onRead = null;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryFile('mediainfo-behavior', 'movie.mkv');
        file_put_contents($this->path, 'recorded media fixture');
        $this->output = $this->fixture('MediaInfo/truncated-matroska.json');
        $this->cached = Result::success();
        $this->commandResult = Result::success();
        $this->writeResult = Result::success();
        $this->fallbackResult = Result::invalidMetadataFailure('No fallback record');
        $this->spy = new SpyLogger();
        $this->probe = new InProcessPathAnswerProbe();
        $this->heldFiles = new FixedHeldFileProbe();

        $this->repository = self::createStub(MediaInfoRepository::class);
        $this->markedUnreadable = [];
        $this->repository->method('markDetailedUnreadable')->willReturnCallback(function (MediaInfoGeneral $readFrom): Result {
            $this->markedUnreadable[] = $readFrom->mediaFileId;

            return Result::successWithInt(1);
        });
        $this->repository->method('findLiveMediaFileByPath')->willReturnCallback(
            fn(): ?array => $this->tracked ? $this->row() : null,
        );
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(fn(): array => [$this->row()]);
        $this->repository->method('getLiveMediaFileIdsInScope')->willReturn([42]);
        $this->repository->method('findGeneralByMediaFileId')->willReturnCallback(fn(): Result => $this->cached);
        $this->repository->method('hasAnyTrackOrMusicRow')->willReturnCallback(fn(): bool => $this->hasTracks);
        $this->repository->method('replaceRecord')->willReturnCallback(function (MediaInfoRecord $record): Result {
            $this->writes[] = $record;
            return $this->writeResult;
        });
        $this->repository->method('replaceRecordOver')->willReturnCallback(function (MediaInfoRecord $record): Result {
            $this->writes[] = $record;
            return $this->writeResult->isFailure() ? $this->writeResult : Result::successWithBool(true);
        });
        $this->repository->method('findRecordByMediaFileId')->willReturnCallback(
            fn(): Result => $this->fetchResult ?? ($this->writes === []
                ? Result::success()
                : Result::successWithObject($this->writes[count($this->writes) - 1])),
        );
    }

    /** The recorded truncated container still supplies readable tracks that reach SQLite. */
    public function testRecordedTracksAreStoredAndLoadedWithTheirFlagsAndCodecs(): void
    {
        $this->useRealRepository();

        $result = $this->service()->getMediaInfo($this->taskFile());
        self::assertTrue($result->isSuccess());
        $record = $result->getValue();
        self::assertSame([
            [42, (int) filesize($this->path), (int) filemtime($this->path), 1, 1, 2, 'Matroska'],
            [[42, 'HEVC', 'V_MPEGH/ISO/HEVC', true, false]],
            [[42, 'Vorbis', 'A_VORBIS', 'ja', 'JA', false, false]],
            [[42, 'UTF-8', 'S_TEXT/UTF8', 'en', 'EN', false, true], [42, 'ASS', 'S_TEXT/ASS', 'en', 'EN', true, false]],
        ], [
            [$record->general?->mediaFileId, $record->general?->sourceSize, $record->general?->sourceMtime,
                $record->general?->videoCount, $record->general?->audioCount, $record->general?->textCount, $record->general?->format],
            array_map(static fn($track): array => [$track->mediaFileId, $track->format, $track->codecId, $track->default, $track->forced], $record->videoTracks),
            array_map(static fn($track): array => [$track->mediaFileId, $track->format, $track->codecId, $track->language, $track->languageNormalized, $track->default, $track->forced], $record->audioTracks),
            array_map(static fn($track): array => [$track->mediaFileId, $track->format, $track->codecId, $track->language, $track->languageNormalized, $track->default, $track->forced], $record->textTracks),
        ]);
    }

    /** Failures retain their subtype and stop before a record is written. */
    #[DataProvider('failureCases')]
    public function testFailuresStopAtTheirBoundary(string $entry, string $case, ResultSubtype $subtype, int $writes): void
    {
        $payload = $this->payload();
        $this->configureFailure($case);
        $payload['mediainfoJson'] = $this->output;
        $service = $this->service();
        $result = match ($entry) {
            'tracked' => $service->getMediaInfo($this->taskFile()),
            'memory' => $service->getMediaInfoForPathInMemory($this->path),
            default => $this->applyPayload($service, $payload)[0],
        };

        self::assertSame([ResultStatus::Failure, $subtype, $writes, 0], [
            $result->getStatus(), $result->getSubtype(), count($this->writes), $this->fallbackCalls,
        ]);
    }

    /** @return iterable<string, array{string, string, ResultSubtype, int}> */
    public static function failureCases(): iterable
    {
        foreach (['tracked', 'memory', 'payload'] as $entry) {
            foreach (['empty', 'malformed', 'truncated'] as $case) {
                yield "$entry $case" => [$entry, $case, ResultSubtype::InvalidJsonFailure, 0];
            }
            foreach (['no media', 'null media', 'scalar', 'no general'] as $case) {
                if ($entry !== 'memory' && in_array($case, ['no media', 'null media'], true)) {
                    continue;
                }
                yield "$entry $case" => [$entry, $case, ResultSubtype::InvalidMetadataFailure, 0];
            }
            // A pool payload for a vanished file is counted gone; see the test below.
            if ($entry !== 'payload') {
                yield "$entry gone" => [$entry, 'gone', ResultSubtype::FileNotFoundFailure, 0];
            }
        }
        foreach (['tracked', 'memory'] as $entry) {
            yield "$entry command" => [$entry, 'command', ResultSubtype::InvalidMetadataFailure, 0];
        }
        foreach (['tracked', 'payload'] as $entry) {
            yield "$entry write" => [$entry, 'write', ResultSubtype::DatabaseFailure, 1];
        }
        yield 'tracked untracked' => ['tracked', 'untracked', ResultSubtype::InvalidMetadataFailure, 0];
        yield 'tracked cache' => ['tracked', 'cache', ResultSubtype::DatabaseFailure, 0];
        yield 'tracked fetch' => ['tracked', 'fetch', ResultSubtype::DatabaseFailure, 1];
        yield 'tracked missing record' => ['tracked', 'missing record', ResultSubtype::InvalidMetadataFailure, 1];
        yield 'tracked missing stored general' => ['tracked', 'missing stored general', ResultSubtype::InvalidMetadataFailure, 1];
    }

    /**
     * Worker status determines the Result and the population counters.
     * @param list<int> $counts
     */
    #[DataProvider('workerStatuses')]
    public function testWorkerStatusesDetermineTheOutcome(string $status, ResultStatus $expected, ?ResultSubtype $subtype, array $counts): void
    {
        [$result, $stats] = $this->applyPayload($this->service(), ['status' => $status, 'mediaFileId' => 42, 'filePath' => $this->path]);
        self::assertSame([$expected, $subtype, $counts, []], [$result->getStatus(), $result->getSubtype(), array_values($stats), $this->writes]);
    }

    /** @return iterable<string, array{string, ResultStatus, ?ResultSubtype, list<int>}> */
    public static function workerStatuses(): iterable
    {
        yield 'failed' => ['failed', ResultStatus::Failure, ResultSubtype::CommandFailure, [1, 0, 0, 1, 0]];
        yield 'skipped' => ['skipped', ResultStatus::NoOp, null, [1, 1, 0, 0, 0]];
        yield 'unknown' => ['unexpected', ResultStatus::Failure, ResultSubtype::InvalidMetadataFailure, [1, 0, 0, 1, 0]];
    }

    /** Matching source stats skip probing, while either changed stat requires probing. */
    #[DataProvider('freshnessCases')]
    public function testFreshnessUsesBothSourceStats(int $sizeDelta, int $mtimeDelta, bool $hasContent, bool $hasTracks, bool $marked, bool $refresh): void
    {
        $general = new MediaInfoGeneral(
            mediaFileId: 42,
            sourceMtime: (int) filemtime($this->path) + $mtimeDelta,
            sourceSize: (int) filesize($this->path) + $sizeDelta,
            format: $hasContent ? 'Matroska' : null,
        );
        $this->cached = Result::successWithObject($marked ? $general->withUnreadableMarker() : $general);
        $this->hasTracks = $hasTracks;
        $stats = $this->service()->populateForMediaFileIds([42]);
        self::assertSame([
            ['processed' => 1, 'skipped' => $refresh ? 0 : 1, 'refreshed' => $refresh ? 1 : 0, 'failed' => 0, 'gone' => 0],
            $refresh ? 1 : 0, $refresh ? 1 : 0,
        ], [$stats, $this->commandCalls, count($this->writes)]);
    }

    /** @return iterable<string, array{int, int, bool, bool, bool, bool}> */
    public static function freshnessCases(): iterable
    {
        yield 'same stats' => [0, 0, true, false, false, false];
        yield 'size changed' => [1, 0, true, false, false, true];
        yield 'mtime changed' => [0, 60, true, false, false, true];
        yield 'empty row' => [0, 0, false, false, false, true];
        yield 'track rows' => [0, 0, false, true, false, false];
        yield 'unreadable marker' => [0, 0, false, false, true, false];
        yield 'marked size changed' => [1, 0, false, false, true, true];
        yield 'marked mtime changed' => [0, 60, false, false, true, true];
    }

    /** A completed worker payload stores its source stats without running another probe. */
    public function testWorkerPayloadStoresTheParsedRecord(): void
    {
        [$result, $stats] = $this->applyPayload($this->service(), $this->payload());
        self::assertSame([ResultStatus::Success, [1, 0, 1, 0, 0], 0, 42, 'Matroska', (int) filesize($this->path), (int) filemtime($this->path)], [
            $result->getStatus(), array_values($stats), $this->commandCalls,
            $this->writes[0]->general?->mediaFileId, $this->writes[0]->general?->format,
            $this->writes[0]->general?->sourceSize, $this->writes[0]->general?->sourceMtime,
        ]);
    }

    /** Serial regeneration stores the current source stats once. */
    public function testChangedWorkerSourceKeepsTheRegeneratedRecord(): void
    {
        self::assertSame(22, filesize($this->path));
        $payload = $this->payload();
        $payload['sourceSize'] = 21;
        [$result, $stats] = $this->applyPayload($this->service(), $payload);

        self::assertTrue($result->isSuccess());
        self::assertSame([1, 0, 1, 0, 0], array_values($stats));
        self::assertSame([22], array_map(static fn(MediaInfoRecord $record): ?int => $record->general?->sourceSize, $this->writes));
        self::assertSame((int) filemtime($this->path), $this->writes[0]->general?->sourceMtime);
        self::assertSame(1, $this->commandCalls);
    }

    /** Failed regeneration stops a worker payload whose source changes before application. */
    public function testChangedWorkerSourcePropagatesRegenerationFailure(): void
    {
        $payload = $this->payload();
        $payload['sourceSize']--;
        $this->commandResult = Result::commandFailure('Probe fails during regeneration');
        [$result, $stats] = $this->applyPayload($this->service(), $payload);
        self::assertSame([ResultStatus::Failure, ResultSubtype::InvalidMetadataFailure, [1, 0, 0, 1, 0], [], 1], [
            $result->getStatus(), $result->getSubtype(), array_values($stats), $this->writes, $this->commandCalls,
        ]);
    }

    /** A forced payload uses the worker stats even if the file disappears afterward. */
    public function testForcedPayloadDoesNotRestatTheSource(): void
    {
        $payload = $this->payload();
        unlink($this->path);
        clearstatcache(true, $this->path);
        [$result, $stats] = $this->applyPayload($this->service(), $payload, true);
        self::assertSame([ResultStatus::Success, [1, 0, 1, 0, 0], $payload['sourceSize'], $payload['sourceMtime']], [
            $result->getStatus(), array_values($stats), $this->writes[0]->general?->sourceSize, $this->writes[0]->general?->sourceMtime,
        ]);
    }

    /** A pool payload whose file was removed while its folder answers is gone, not failed. */
    public function testAPayloadForAFileRemovedMeanwhileIsCountedGone(): void
    {
        $payload = $this->payload();
        $this->configureFailure('gone');
        $payload['mediainfoJson'] = $this->output;
        [$result, $stats] = $this->applyPayload($this->service(), $payload);

        self::assertSame([ResultStatus::NoOp, [1, 1, 0, 0, 1], []], [$result->getStatus(), array_values($stats), $this->writes]);
        self::assertContains(
            PathNormalizer::forDisplay($this->path) . ' was replaced or removed before its media info was read.',
            $this->spy->messagesAt(LogLevel::Info),
        );
    }

    /** A file removed after listing is gone before the serial probe runs, not failed. */
    public function testFileRemovedBetweenListingAndProbingIsCountedGone(): void
    {
        $stages = [];
        $stats = $this->service()->populateForMediaFileIds([42], function (int $id, string $stage) use (&$stages): void {
            $stages[] = [$id, $stage];
            if ($stage === 'before') {
                unlink($this->path);
                clearstatcache(true, $this->path);
            }
        });
        self::assertSame([[1, 1, 0, 0, 1], [[42, 'before'], [42, 'gone']], 0, []], [
            array_values($stats), $stages, $this->commandCalls, $this->writes,
        ]);
    }

    /** An empty worker path cannot recover a null media section. */
    public function testEmptyWorkerPathKeepsTheMetadataFailure(): void
    {
        $payload = $this->payload();
        $payload['filePath'] = '';
        $payload['mediainfoJson'] = $this->fixture('AdversarialParserInput/mediainfo/media-null.json');
        $this->fallbackResult = Result::successWithObject(new MediaInfoRecord(new MediaInfoGeneral(format: 'MPEG Audio')));
        [$result, $stats] = $this->applyPayload($this->service(), $payload, true);
        self::assertSame([ResultStatus::Failure, ResultSubtype::InvalidMetadataFailure, [1, 0, 0, 1, 0], 0, []], [
            $result->getStatus(), $result->getSubtype(), array_values($stats), $this->fallbackCalls, $this->writes,
        ]);
    }

    /** Transient reads keep source stats and leave the repository untouched. */
    public function testTransientReadKeepsParsedTracksWithoutWriting(): void
    {
        $result = $this->service()->getMediaInfoForPathInMemory($this->path);
        self::assertTrue($result->isSuccess());
        $record = $result->getValue();
        self::assertSame([0, (int) filesize($this->path), (int) filemtime($this->path), 1, 1, 2, []], [
            $record->general?->mediaFileId, $record->general?->sourceSize, $record->general?->sourceMtime,
            count($record->videoTracks), count($record->audioTracks), count($record->textTracks), $this->writes,
        ]);
    }

    /**
     * An empty parsed record uses the fallback. A stored read that stays empty takes the
     * unreadable verdict, which is a warning and a counted failure, and a transient read
     * stores nothing.
     */
    #[DataProvider('fallbackCases')]
    public function testEmptyRecordFallbackRespectsPersistence(string $entry, bool $recovered): void
    {
        $this->output = $this->fixture('Ffprobe/mediainfo-unreadable-mp3.json');
        if ($recovered) {
            $this->fallbackResult = Result::successWithObject(new MediaInfoRecord(new MediaInfoGeneral(format: 'MPEG Audio')));
        }
        $service = $this->service();
        $result = $entry === 'memory'
            ? $service->getMediaInfoForPathInMemory($this->path)
            : $this->applyPayload($service, $this->payload())[0];
        $verdict = $entry === 'payload' && !$recovered;
        self::assertSame(!$verdict, $result->isSuccess());
        if ($verdict) {
            self::assertSame(\App\Core\Models\LogLevel::Warning, $result->getLogLevel());
            self::assertStringContainsString('MediaInfo described no content', $result->getMessage());
        }
        $record = $entry === 'memory' ? $result->getValue() : $this->writes[0];
        if (!$record instanceof MediaInfoRecord) {
            self::fail('The successful read must supply a record.');
        }
        self::assertSame([$recovered ? 'MPEG Audio' : null, !$recovered && $entry !== 'memory', 1, $entry === 'memory' ? 0 : 1], [
            $record->general?->format, $record->general?->hasUnreadableMarker(), $this->fallbackCalls, count($this->writes),
        ]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function fallbackCases(): iterable
    {
        yield 'memory recovered' => ['memory', true];
        yield 'memory refused' => ['memory', false];
        yield 'payload recovered' => ['payload', true];
        yield 'payload refused' => ['payload', false];
    }

    /** A missing media section returns the fallback record. */
    public function testMissingMediaWorkerRecoveryReturnsTheFallbackRecord(): void
    {
        $record = new MediaInfoRecord(new MediaInfoGeneral(mediaFileId: 42, format: 'MPEG Audio'));
        $this->output = '{}';
        $this->fallbackResult = Result::successWithObject($record);
        $method = new ReflectionMethod(MediaInfoService::class, 'recoverFromEmptyMediaSection');

        self::assertSame($record, $method->invoke($this->service(), $this->path, 42, (int) filemtime($this->path), 22));
        self::assertSame(1, $this->fallbackCalls);
        [$result, $stats] = $this->applyPayload($this->service(), $this->payload());
        self::assertTrue($result->isSuccess());
        self::assertSame([1, 0, 1, 0, 0], array_values($stats));
        self::assertSame([$record], $this->writes);
    }

    /** A null media section in a worker payload can recover through ffprobe. */
    #[DataProvider('nullMediaCases')]
    public function testNullMediaWorkerRecovery(bool $recovered): void
    {
        $this->output = $this->fixture('AdversarialParserInput/mediainfo/media-null.json');
        if ($recovered) {
            $this->fallbackResult = Result::successWithObject(new MediaInfoRecord(new MediaInfoGeneral(format: 'MPEG Audio')));
        }
        [$result, $stats] = $this->applyPayload($this->service(), $this->payload());
        self::assertSame([
            $recovered ? ResultStatus::Success : ResultStatus::Failure,
            $recovered ? null : ResultSubtype::InvalidMetadataFailure,
            $recovered ? [1, 0, 1, 0, 0] : [1, 0, 0, 1, 0], 1, 1, !$recovered,
        ], [
            $result->getStatus(), $result->getSubtype(), array_values($stats), $this->fallbackCalls, count($this->writes),
            $this->writes[0]->general?->hasUnreadableMarker(),
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function nullMediaCases(): iterable
    {
        yield 'recovered' => [true];
        yield 'refused' => [false];
    }

    /**
     * A file mediainfo cannot read stores a verdict carrying the file's stats, the next scan
     * finds it fresh and runs nothing, a forced refresh reads it again, and the failure is
     * one warning with no error. A timeout is read twice per run, because one timeout with
     * the folder answering does not tell the file from a share that has just come back.
     */
    #[DataProvider('unreadableReads')]
    public function testAnUnreadableFileIsReadOnceUntilAForcedRefresh(string $case): void
    {
        $this->configureUnreadable($case);

        $first = $this->service()->populateForMediaFileIds([42]);
        $verdict = $this->writes[0]->general ?? null;
        self::assertNotNull($verdict, 'the first read must store a verdict');
        $warnings = $this->spy->messagesAt(LogLevel::Warning);
        $this->cached = Result::successWithObject($verdict);
        $second = $this->service()->populateForMediaFileIds([42]);
        $callsBeforeForce = $this->commandCalls;
        $this->service()->populateForLibraryForceRefresh(['/library']);

        $readsPerRun = $case === 'timeout' ? 2 : 1;
        self::assertSame([
            [1, 1, 0, 1, 0], [1, 1, 0, 0, 0], $readsPerRun, 2 * $readsPerRun,
            [true, (int) filesize($this->path), (int) filemtime($this->path)],
            1, true, [],
        ], [
            array_values($first), array_values($second), $callsBeforeForce, $this->commandCalls,
            [$verdict->hasUnreadableMarker(), $verdict->sourceSize, $verdict->sourceMtime],
            count($warnings), str_starts_with($warnings[0] ?? '', 'MediaInfo could not read ' . $this->path . ': '),
            $this->spy->messagesAt(LogLevel::Error),
        ]);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableReads(): iterable
    {
        yield 'timeout' => ['timeout'];
        yield 'no media section' => ['no media'];
        yield 'null media section' => ['null media'];
    }

    /** A failed read of a file that changed or went away meanwhile stores no verdict. */
    #[DataProvider('vanishingCases')]
    public function testATimeoutOnAFileThatChangedStoresNoVerdict(string $case): void
    {
        $this->configureUnreadable('timeout');
        $this->repository = self::createStub(MediaInfoRepository::class);
        $this->repository->method('getLiveMediaFilesByIds')->willReturnCallback(fn(): array => [$this->row()]);
        $this->repository->method('findGeneralByMediaFileId')->willReturnCallback(function () use ($case): Result {
            // The read starts from these stats, and the file moves on before the verdict.
            if ($case === 'gone') {
                unlink($this->path);
            } else {
                file_put_contents($this->path, 'grown while mediainfo was reading it');
            }
            clearstatcache(true, $this->path);

            return Result::success();
        });
        $this->repository->method('replaceRecord')->willReturnCallback(function (MediaInfoRecord $record): Result {
            $this->writes[] = $record;
            return Result::success();
        });

        $stats = $this->service()->populateForMediaFileIds([42]);

        // A file that went away is gone rather than failed, and one that changed stays failed.
        self::assertSame(
            [$case === 'gone' ? [1, 1, 0, 0, 1] : [1, 1, 0, 1, 0], [], 2],
            [array_values($stats), $this->writes, $this->commandCalls],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function vanishingCases(): iterable
    {
        yield 'changed' => ['changed'];
        yield 'gone' => ['gone'];
    }

    /**
     * A pool read's timeout, followed by a second timeout with the folder answering, stores the
     * verdict only while the file keeps the stats the read began from.
     */
    #[DataProvider('readTimeouts')]
    public function testAReadTimeoutStoresAVerdictForAnUnchangedFile(int $sizeDelta, int $writes): void
    {
        $this->configureUnreadable('timeout');
        [$result, $stats] = $this->applyPayload($this->service(), [
            'status'      => MediaInfoReadPool::STATUS_UNREADABLE,
            'mediaFileId' => 42,
            'filePath'    => $this->path,
            'sourceSize'  => (int) filesize($this->path) + $sizeDelta,
            'sourceMtime' => (int) filemtime($this->path),
            'error'       => 'MediaInfo timed out after 48 s',
        ]);

        self::assertSame(
            [ResultStatus::Failure, LogLevel::Warning, [1, 0, 0, 1, 0], $writes, $writes === 1, 1],
            [
                $result->getStatus(), $result->getLogLevel(), array_values($stats), count($this->writes),
                ($this->writes[0] ?? null)?->general?->hasUnreadableMarker() ?? false, $this->commandCalls,
            ],
        );
        self::assertStringContainsString('MediaInfo timed out twice while its folder answered', $result->getMessage());
        if ($writes === 1) {
            self::assertTrue($this->writes[0]->general?->readsTimedOut(), 'The verdict says that it stands for timeouts.');
        }
    }

    /** A verdict for a file no reader could describe does not say that its reads timed out. */
    public function testAVerdictForAFileNoReaderDescribesIsNotATimeout(): void
    {
        $this->configureUnreadable('no media');

        $this->service()->populateForMediaFileIds([42]);

        self::assertSame(
            [true, false],
            [$this->writes[0]->general?->hasUnreadableMarker(), $this->writes[0]->general?->readsTimedOut()],
        );
    }

    /** A plain scan skips a file marked after timeouts, as it skips any marked file. */
    public function testAPlainRunSkipsAFileMarkedAfterTimeouts(): void
    {
        $this->cached = Result::successWithObject($this->markedGeneral(timedOut: true));
        $this->configureUnreadable('timeout');

        $stats = $this->service()->populateForMediaFileIds([42]);

        self::assertSame([[1, 1, 0, 0, 0], 0, 0], [array_values($stats), $this->commandCalls, count($this->writes)]);
    }

    /**
     * A Scan & Update reads a file marked after timeouts once more, with one try. When that
     * read times out too the marker stays as it is, nothing is written, the file counts as
     * skipped, and a notice says so, so the file costs the run one time limit.
     */
    public function testAScanAndUpdateReadsAFileMarkedAfterTimeoutsOnceAndKeepsTheMarker(): void
    {
        $this->cached = Result::successWithObject($this->markedGeneral(timedOut: true));
        $this->configureUnreadable('timeout');

        $stats = $this->service()->populateForMediaFileIds([42], null, null, [], true);

        self::assertSame(
            [[1, 1, 0, 0, 0], 1, 0, []],
            [array_values($stats), $this->commandCalls, count($this->writes), $this->spy->messagesAt(LogLevel::Warning)],
        );
        self::assertCount(1, array_filter(
            $this->spy->messagesAt(LogLevel::Notice),
            fn(string $line): bool => $line === 'MediaInfo timed out again on ' . PathNormalizer::forDisplay($this->path) . NameMark::fromStars(', so the file stays marked as unreadable. The next *Scan & Update* reads it once more, and a plain scan skips it until the file changes.'),
        ), implode("\n", $this->spy->messagesAt(LogLevel::Notice)));
    }

    /** The same holds for a read that timed out in the pool: one try, and the marker stays. */
    public function testAPoolTimeoutOfAFileMarkedAfterTimeoutsKeepsTheMarkerWithoutASecondRead(): void
    {
        $this->cached = Result::successWithObject($this->markedGeneral(timedOut: true));
        $this->configureUnreadable('timeout');
        $service = $this->service();
        new \ReflectionProperty(MediaInfoService::class, 'readsTimedOutOnceMore')->setValue($service, true);

        [$result, $stats] = $this->applyPayload($service, [
            'status'      => MediaInfoReadPool::STATUS_UNREADABLE,
            'mediaFileId' => 42,
            'filePath'    => $this->path,
            'sourceSize'  => (int) filesize($this->path),
            'sourceMtime' => (int) filemtime($this->path),
            'error'       => 'MediaInfo timed out after 45 s',
        ]);

        self::assertSame(
            [true, [1, 1, 0, 0, 0], 0, 0],
            [$result->isSuccess(), array_values($stats), $this->commandCalls, count($this->writes)],
        );
    }

    /** A file marked after timeouts that a Scan & Update can read is stored, and its marker goes. */
    public function testAScanAndUpdateStoresAFileMarkedAfterTimeoutsThatItCanReadNow(): void
    {
        $this->cached = Result::successWithObject($this->markedGeneral(timedOut: true));

        $stats = $this->service()->populateForMediaFileIds([42], null, null, [], true);

        self::assertSame(
            [[1, 0, 1, 0, 0], 1, 1, false],
            [array_values($stats), $this->commandCalls, count($this->writes), $this->writes[0]->general?->hasUnreadableMarker()],
        );
    }

    /** A file no reader could describe, such as a text file, is never read again, not by a Scan & Update either. */
    public function testAScanAndUpdateNeverReadsAFileNoReaderCouldDescribe(): void
    {
        $this->cached = Result::successWithObject($this->markedGeneral(timedOut: false));

        $stats = $this->service()->populateForMediaFileIds([42], null, null, [], true);

        self::assertSame([[1, 1, 0, 0, 0], 0, 0], [array_values($stats), $this->commandCalls, count($this->writes)]);
    }

    /** A General row that describes nothing and carries the marker, with the file's own stats. */
    private function markedGeneral(bool $timedOut): MediaInfoGeneral
    {
        return new MediaInfoGeneral(
            mediaFileId: 42,
            sourceMtime: (int) filemtime($this->path),
            sourceSize: (int) filesize($this->path),
        )->withUnreadableMarker($timedOut);
    }

    /**
     * A pool read's timeout on a folder that does not answer is the share's, not the file's.
     * The service waits for the folder, says so in the log, reads the file again once it
     * answers, and stores what the read found with no verdict and no failure.
     */
    public function testAReadTimeoutOnASilentFolderIsReadAgainOnceItAnswers(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([dirname($this->path) => 2]);

        [$result, $stats] = $this->applyPayload($this->service(), [
            'status'      => MediaInfoReadPool::STATUS_UNREADABLE,
            'mediaFileId' => 42,
            'filePath'    => $this->path,
            'sourceSize'  => (int) filesize($this->path),
            'sourceMtime' => (int) filemtime($this->path),
            'error'       => 'MediaInfo timed out after 48 s',
        ]);

        self::assertSame(
            [ResultStatus::Success, [1, 0, 1, 0, 0], 1, false, 1, 2, []],
            [
                $result->getStatus(), array_values($stats), count($this->writes),
                $this->writes[0]->general?->hasUnreadableMarker(), $this->commandCalls, count($probe->silences),
                $this->spy->messagesAt(LogLevel::Warning),
            ],
        );
        self::assertCount(1, array_filter(
            $this->spy->messagesAt(LogLevel::Notice),
            fn(string $line): bool => str_starts_with($line, 'Waiting for ' . PathNormalizer::forDisplay(dirname($this->path)) . ' to answer.'),
        ));
    }

    /**
     * A Windows SMB client fails every open at once while its server is silent, so a read
     * there comes back empty rather than timing out. The verdict gate finds the folder silent
     * and stores nothing, and the file is read again once the folder answers.
     */
    public function testAnEmptyAnswerOnASilentFolderIsReadAgainAndGetsNoVerdict(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([dirname($this->path) => 1]);
        $payload = $this->payload();
        $payload['mediainfoJson'] = $this->fixture('AdversarialParserInput/mediainfo/empty-object.json');
        $this->fallbackResult = Result::invalidMetadataFailure('ffprobe read no content either', LogLevel::Debug);

        [$result, $stats] = $this->applyPayload($this->service(), $payload, true);

        self::assertSame(
            [ResultStatus::Success, [1, 0, 1, 0, 0], 1, false, 1, 2, []],
            [
                $result->getStatus(), array_values($stats), count($this->writes),
                $this->writes[0]->general?->hasUnreadableMarker(), $this->commandCalls, count($probe->silences),
                $this->spy->messagesAt(LogLevel::Warning),
            ],
        );
        self::assertCount(1, array_filter(
            $this->spy->messagesAt(LogLevel::Notice),
            fn(string $line): bool => str_starts_with($line, 'MediaInfo could not read ' . PathNormalizer::forDisplay($this->path) . ' while its folder did not answer.'),
        ));
    }

    /**
     * A pool reads ahead, so an answer it read during a share's silence can arrive after the
     * share answers again. An empty one from a share that went silent in this run is read
     * again by MediaInfo, rather than standing in for a read through ffprobe or a verdict.
     */
    public function testAnEmptyPoolAnswerFromAShareThatWentSilentIsReadAgain(): void
    {
        $this->probe = new class implements PathAnswerProbe {
            private int $calls = 0;

            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = SettingsRegistry::CHILD_START_SECONDS): PathAnswers
            {
                if ($this->calls++ === 0) {
                    $onSilence($paths[0], $patienceSeconds);
                }

                return PathAnswers::answered();
            }
        };
        $service = $this->service();
        $this->applyPayload($service, ['status' => 'failed', 'mediaFileId' => 42, 'filePath' => $this->path, 'error' => 'cannot open'], true);
        $payload = $this->payload();
        $payload['mediainfoJson'] = $this->fixture('AdversarialParserInput/mediainfo/empty-object.json');
        [$writes, $calls] = [count($this->writes), $this->commandCalls];

        [$result, $stats] = $this->applyPayload($service, $payload, true);

        self::assertSame(
            [ResultStatus::Success, [1, 0, 1, 0, 0], 1, 1, 0, false],
            [
                $result->getStatus(), array_values($stats), count($this->writes) - $writes, $this->commandCalls - $calls,
                $this->fallbackCalls, $this->writes[count($this->writes) - 1]->general?->hasUnreadableMarker(),
            ],
        );
    }

    /**
     * A read in this process hands MediaInfo a path past MAX_PATH in the extended form a tool
     * opens on Windows. Given the stored spelling, MediaInfo answers with no media section.
     */
    public function testAnInProcessReadNamesALongPathInTheToolSpelling(): void
    {
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $runner->method('output')->willReturn('{}');
        $path = '//nas/media/' . str_repeat('a', 130) . '/' . str_repeat('b', 130) . '/Movie.mkv';

        (new ReflectionMethod(MediaInfoService::class, 'generateMediaInfoJson'))->invoke($this->serviceWith($runner), 42, $path, MediaInfoParseSpeed::Standard);

        self::assertSame(WindowsLongPath::forToolArgument($path), end($argv));
    }

    /**
     * MediaInfo 26.12 ends with exit code 1 on a file it cannot open, where earlier releases gave the
     * same answer with exit code 0. The answer stays the answer, so the caller asks ffprobe.
     */
    public function testAnAnswerWithNoMediaSectionIsTakenWithExitCode1(): void
    {
        $answer = '{"creatingLibrary":{"name":"MediaInfoLib","version":"26.12"},"media":null}';

        $read = $this->failedRead($answer, 1, false);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame($answer, $read->getValue());
    }

    /** A failure that gives no such answer, and a read that ran out of time, stay failures. */
    public function testAFailureWithNoAnswerStaysAFailure(): void
    {
        self::assertTrue($this->failedRead('', 1, false)->isFailure());
        self::assertTrue($this->failedRead('{"media":null}', 3, false)->isFailure());
        self::assertTrue($this->failedRead('{"media":null}', 1, true)->isFailure());
    }

    /** @return Result<string> */
    private function failedRead(string $stdout, int $exitCode, bool $timedOut): Result
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturn(Result::commandFailure('mediainfo ended with exit code ' . $exitCode));
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('timedOut')->willReturn($timedOut);
        $runner->method('stdout')->willReturn($stdout);
        $runner->method('output')->willReturn($stdout . "\nE: File not found: Movie.mkv");

        $read = (new ReflectionMethod(MediaInfoService::class, 'generateMediaInfoJson'))->invoke($this->serviceWith($runner), 42, $this->path, MediaInfoParseSpeed::Standard);
        self::assertInstanceOf(Result::class, $read);

        /** @var Result<string> $read */
        return $read;
    }

    /**
     * A read that failed outright, in a pool worker or in this process, is read again when its
     * folder turns out silent, and stays a failure when the folder answers at once.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function failedReadsOnAFolder(): iterable
    {
        yield 'a worker failure, the folder silent' => ['worker', 1];
        yield 'a worker failure, the folder answering' => ['worker', 0];
        yield 'a serial failure, the folder silent' => ['serial', 1];
        yield 'a serial failure, the folder answering' => ['serial', 0];
    }

    #[DataProvider('failedReadsOnAFolder')]
    public function testAFailedReadIsReadAgainOnlyWhenItsFolderWasSilent(string $entry, int $silences): void
    {
        if ($entry === 'worker') {
            $this->probe = new HeldPathAnswerProbe([dirname($this->path) => $silences]);
            $service = $this->service();
            [, $stats] = $this->applyPayload($service, ['status' => 'failed', 'mediaFileId' => 42, 'filePath' => $this->path, 'error' => 'cannot open'], true);
        } else {
            $this->folderSilentFromTheRead($silences);
            $service = $this->service();
            $this->reads = [[Result::commandFailure('The network path was not found'), false]];
            $stats = $service->populateForMediaFileIds([42]);
        }

        // A serial failure is counted as skipped too, as applyRowPopulation() always has.
        $readsBefore = $entry === 'worker' ? 0 : 1;
        $failed = $entry === 'worker' ? [1, 0, 0, 1, 0] : [1, 1, 0, 1, 0];
        self::assertSame(
            $silences === 1 ? [[1, 0, 1, 0, 0], 1, $readsBefore + 1] : [$failed, 0, $readsBefore],
            [array_values($stats), count($this->writes), $this->commandCalls],
        );
    }

    /**
     * A serial read that timed out while its folder was silent is read again in the same
     * run. A read that timed out with the folder answering, as when a share answers again in
     * the last seconds of a read, is read again too, and neither stores a verdict.
     *
     * @return iterable<string, array{int}>
     */
    public static function timeoutsBeforeASuccessfulRead(): iterable
    {
        yield 'the folder silent at the timeout' => [1];
        yield 'the folder answering at the timeout' => [0];
    }

    #[DataProvider('timeoutsBeforeASuccessfulRead')]
    public function testATimeoutFollowedByAGoodReadStoresTheReadAndNoVerdict(int $silences): void
    {
        $this->folderSilentFromTheRead($silences);
        $this->reads = [[Result::commandFailure('Command timed out after 45s'), true]];

        $stats = $this->service()->populateForMediaFileIds([42]);

        self::assertSame(
            [[1, 0, 1, 0, 0], 1, false, 2, []],
            [
                array_values($stats), count($this->writes), $this->writes[0]->general?->hasUnreadableMarker(),
                $this->commandCalls, $this->spy->messagesAt(LogLevel::Warning),
            ],
        );
    }

    /**
     * A folder that goes silent on every read leaves the file failed for this run with no
     * verdict, so the next scan reads it again, and the reads stop at the cap.
     */
    public function testAFolderSilentOnEveryReadFailsWithoutAVerdict(): void
    {
        $this->folderSilentFromTheRead(1);
        $this->configureUnreadable('timeout');

        $stats = $this->service()->populateForMediaFileIds([42]);

        $warnings = $this->spy->messagesAt(LogLevel::Warning);
        self::assertSame([[1, 1, 0, 1, 0], [], 3, 1], [array_values($stats), $this->writes, $this->commandCalls, count($warnings)]);
        self::assertStringContainsString('stopped answering during each of 3 reads', $warnings[0]);
    }

    /**
     * A worker timeout on a share that stays silent past the pass's budget leaves the file
     * unread. The wait ends at the budget, nothing is written or counted as failed, and a later
     * file on that share is left unread without the share being asked again.
     */
    public function testAShareSilentPastItsBudgetLeavesItsFilesUnreadWithoutWaitingAgain(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([dirname($this->path) => PHP_INT_MAX]);
        $service = $this->service();
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: false);
        (new \ReflectionProperty(MediaInfoService::class, 'shares'))->setValue($service, $budget);

        [$timedOut, $timedOutStats] = $this->applyPayload($service, [
            'status'      => MediaInfoReadPool::STATUS_UNREADABLE,
            'mediaFileId' => 42,
            'filePath'    => $this->path,
            'sourceSize'  => (int) filesize($this->path),
            'sourceMtime' => (int) filemtime($this->path),
            'error'       => 'MediaInfo timed out after 48 s',
        ]);
        $asked = count($probe->asked);
        [$failed, $failedStats] = $this->applyPayload($service, ['status' => 'failed', 'mediaFileId' => 43, 'filePath' => $this->path, 'error' => 'cannot open']);

        self::assertSame(
            [ResultStatus::NoOp, ResultStatus::NoOp, [1, 1, 0, 0, 0], [1, 1, 0, 0, 0], 40, 1, 0, 0, [$budget->shareOf($this->path) => 2], []],
            [
                $timedOut->getStatus(), $failed->getStatus(), array_values($timedOutStats), array_values($failedStats),
                count($probe->silences), $asked, count($this->writes), $this->commandCalls, $budget->deferred(),
                $this->spy->messagesAt(LogLevel::Warning),
            ],
        );
    }

    /**
     * A stat the system held before it failed counts toward the share's budget. Windows held
     * one for 85 s on the lab guest on 2026-11-11, and the pass then waited its whole 2 min on
     * top, so the share was silent 3 min 25 s before the pass went on.
     */
    public function testAStatHeldBeforeItFailedCountsTowardTheSharesBudget(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([dirname($this->path) => PHP_INT_MAX]);
        $this->clock = new class implements MonotonicClock {
            private float $now = 0.0;

            #[\Override]
            public function now(): float
            {
                // Every reading is 85 s after the last, so the stat between two of them was held.
                return $this->now += 85.0;
            }
        };
        $service = $this->service();
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: false);
        (new \ReflectionProperty(MediaInfoService::class, 'shares'))->setValue($service, $budget);
        $gone = dirname($this->path) . '/gone.mkv';

        [$result, $stats] = $this->applyPayload($service, ['status' => 'refreshed', 'mediaFileId' => 43, 'filePath' => $gone,
            'sourceSize' => 1, 'sourceMtime' => 1, 'mediainfoJson' => $this->output]);

        self::assertSame(
            [ResultStatus::NoOp, [1, 1, 0, 0, 0], 12, true, 0],
            [$result->getStatus(), array_values($stats), count($probe->silences), $budget->holds($gone), count($this->writes)],
        );
    }

    /**
     * A populate with no budget of its own waits on a silent share for the budget at most, and
     * names the share in one warning once it is done.
     */
    public function testAPopulateNamesAShareThatStoppedAnsweringInOneLine(): void
    {
        $this->folderSilentFromTheRead(PHP_INT_MAX);
        $this->configureUnreadable('timeout');

        $stats = $this->service()->populateForMediaFileIds([42]);

        $warnings = $this->spy->messagesAt(LogLevel::Warning);
        self::assertSame([[1, 1, 0, 0, 0], [], 1, 1], [array_values($stats), $this->writes, $this->commandCalls, count($warnings)]);
        self::assertStringStartsWith('Media info skips 1 file under ', $warnings[0]);
        self::assertStringEndsWith(
            ', because it stopped answering for 2 minutes during the media info pass. The next scan that reaches it reads it.',
            $warnings[0],
        );
    }

    /**
     * A forced refresh leaves a root the scan found lost unread, as the gap fill does: no stat,
     * no read and nothing written, so each file keeps the media info it had.
     */
    public function testAForcedRefreshLeavesARootTheScanFoundLostUnread(): void
    {
        $root = dirname($this->path);
        $budget = new SilentShareBudget(lostRoots: [$root], mounts: [], asksBeforeStat: false);

        $stats = $this->service()->populateForLibraryForceRefresh([$root], shares: $budget);

        self::assertSame(
            [[1, 1, 0, 0, 0], [], 0, [$root => 1]],
            [array_values($stats), $this->writes, $this->commandCalls, $budget->deferred()],
        );
    }

    /**
     * The parallel preparation asks a child about its files in one question per share before
     * it stats them, and stats each once on that answer, so a stat waiting on a silent share
     * waits in the child. Each folder is asked once, before its first file, because NFS
     * answers a stat from its cache and the folder's open goes to the server.
     */
    public function testThePreparationAsksAboutEachFolderAndItsFilesInOneQuestionBeforeItStatsThem(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe();
        $folder = dirname($this->path);
        $second = $folder . '/second.mkv';
        file_put_contents($second, 'second fixture');
        $third = $folder . '/third.mkv';
        file_put_contents($third, 'third fixture');

        [$stats, $queued] = $this->prepare([$this->path, $second, $third], new SilentShareBudget(mounts: [], asksBeforeStat: true));

        self::assertSame(
            [[['paths' => [$folder, $this->path, $second, $third], 'patience' => 3.0]], [0, 0, 0, 0, 0], [$this->path, $second, $third]],
            [$probe->asked, array_values($stats), $queued],
        );
    }

    /**
     * A folder silent before its file is asked charges its share, and its files are left
     * unread once the budget is spent, though the file itself would have answered.
     */
    public function testAFolderSilentBeforeItsFileLeavesItsFilesUnreadOnceTheBudgetIsSpent(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([dirname($this->path) => PHP_INT_MAX]);
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: true);

        [$stats, $queued] = $this->prepare([$this->path], $budget);

        self::assertSame(
            [[1, 1, 0, 0, 0], [], [$budget->shareOf($this->path) => 1], false],
            [array_values($stats), $queued, $budget->deferred(), in_array($this->path, $probe->answered, true)],
        );
    }

    /**
     * A file whose child stays silent is never stat'ed by the pass. Its share's budget is spent
     * on it and its folder, and the share is then given up with the files after it.
     */
    public function testAFileSilentBeforeItsStatLeavesItsShareUnreadOnceTheBudgetIsSpent(): void
    {
        $second = dirname($this->path) . '/second.mkv';
        file_put_contents($second, 'second fixture');
        $this->probe = new HeldPathAnswerProbe([$this->path => PHP_INT_MAX, dirname($this->path) => PHP_INT_MAX]);
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: true);

        [$stats, $queued] = $this->prepare([$this->path, $second], $budget);

        $notices = $this->spy->messagesAt(LogLevel::Notice);
        self::assertSame(
            [[2, 2, 0, 0, 0], [], [$budget->shareOf($this->path) => 2], 0.0, dirname($this->path) . ' has not answered for 2 minutes, so the media info pass goes on without it.'],
            [array_values($stats), $queued, $budget->deferred(), $budget->remainingSeconds($budget->shareOf($this->path)), end($notices)],
        );
    }

    /**
     * A file silent at each question while its folder answers still spends a patience of its
     * share's budget each time, so the asking ends once the budget is spent.
     */
    public function testAFileSilentWhileItsFolderAnswersStillEndsWithinTheBudget(): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe([$this->path => PHP_INT_MAX]);
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: true);

        [$stats, $queued] = $this->prepare([$this->path], $budget);

        self::assertSame(
            [[1, 1, 0, 0, 0], [], 40, true],
            [array_values($stats), $queued, count($probe->silences), $budget->holds($this->path)],
        );
    }

    /** A read applied with no answer of its own is asked about alone, and Windows is not asked. */
    public function testAnAppliedReadIsAskedAboutAloneUnlessThePlatformFailsTheStat(): void
    {
        $asked = [];
        foreach ([true, false] as $asks) {
            $this->probe = $probe = new HeldPathAnswerProbe();
            $service = $this->service();
            (new \ReflectionProperty(MediaInfoService::class, 'shares'))->setValue($service, new SilentShareBudget(mounts: [], asksBeforeStat: $asks));
            $this->applyPayload($service, $this->payload());
            $asked[] = array_column($probe->asked, 'paths');
        }

        self::assertSame([[[dirname($this->path), $this->path]], []], $asked);
    }

    /**
     * Runs the parallel preparation over `$paths` under `$budget`, and returns its stats and the
     * files it queued.
     *
     * @param list<string> $paths
     * @return array{array<string, int>, list<string>}
     */
    private function prepare(array $paths, SilentShareBudget $budget): array
    {
        $service = $this->service();
        (new \ReflectionProperty(MediaInfoService::class, 'shares'))->setValue($service, $budget);
        $rows = [];
        foreach ($paths as $index => $path) {
            $rows[] = ['id' => 42 + $index, 'file_path' => $path, 'file_size' => 1, 'file_mtime' => 1];
        }
        /** @var array{stats: array<string, int>, workItems: list<array{filePath: string}>} $prepared */
        $prepared = (new ReflectionMethod(MediaInfoService::class, 'prepareParallelWorkItems'))->invoke($service, $rows, false);

        return [$prepared['stats'], array_column($prepared['workItems'], 'filePath')];
    }

    /** @return iterable<string, array{int, int}> */
    public static function readTimeouts(): iterable
    {
        yield 'unchanged' => [0, 1];
        yield 'changed' => [1, 0];
    }

    /** A command that fails without its deadline passing is the tool's failure, and stores nothing. */
    public function testACommandFailureThatIsNotATimeoutStoresNoVerdict(): void
    {
        $this->commandResult = Result::commandFailure('mediainfo: not found');

        $stats = $this->service()->populateForMediaFileIds([42]);

        self::assertSame([[1, 1, 0, 1, 0], []], [array_values($stats), $this->writes]);
    }

    /**
     * A file another program holds without read sharing runs no tool, stores no verdict and
     * writes one verbose line, and the next scan reads it once the program lets go.
     */
    public function testAHeldFileIsSkippedWithoutAVerdictAndReadByTheNextScan(): void
    {
        $this->heldFiles = FixedHeldFileProbe::holding($this->path);

        $held = $this->service()->populateForMediaFileIds([42]);
        $heldState = [$this->commandCalls, $this->fallbackCalls, $this->writes, $this->spy->messagesAt(LogLevel::Warning)];
        $this->heldFiles = new FixedHeldFileProbe();
        $released = $this->service()->populateForMediaFileIds([42]);

        self::assertSame([[1, 1, 0, 0, 0], [0, 0, [], []]], [array_values($held), $heldState]);
        self::assertCount(1, $this->heldFileLines(LogLevel::Verbose));
        self::assertSame([[1, 0, 1, 0, 0], 1, 1, false], [
            array_values($released), $this->commandCalls, count($this->writes),
            $this->writes[0]->general?->hasUnreadableMarker(),
        ]);
        self::assertSame([[], []], [$this->spy->messagesAt(LogLevel::Warning), $this->spy->messagesAt(LogLevel::Error)]);
    }

    /** The pool is handed no read for a held file, and a free one is queued as before. */
    #[DataProvider('heldOrFree')]
    public function testAHeldFileIsNotQueuedForTheWorkerPool(bool $held): void
    {
        $this->heldFiles = $probe = $held ? FixedHeldFileProbe::holding($this->path) : new FixedHeldFileProbe();
        $method = new ReflectionMethod(MediaInfoService::class, 'buildParallelWorkItemFromRow');

        $item = $method->invoke($this->service(), 42, $this->path, [(int) filesize($this->path), (int) filemtime($this->path)], false);

        self::assertSame([$held, [$this->path], $held ? 1 : 0], [$item === null, $probe->asked, count($this->heldFileLines(LogLevel::Verbose))]);
        self::assertSame([], $this->spy->messagesAt(LogLevel::Warning));
    }

    /** @return iterable<string, array{bool}> */
    public static function heldOrFree(): iterable
    {
        yield 'held' => [true];
        yield 'free' => [false];
    }

    /**
     * A program that opens the file without read sharing after the check, so the read fails,
     * leaves no verdict and no warning, on the serial read and on a pool's payload alike.
     */
    #[DataProvider('readEntries')]
    public function testAFileHeldAfterTheCheckGetsNoVerdictOrWarning(string $entry): void
    {
        $this->configureUnreadable('null media');
        $this->heldFiles = new FixedHeldFileProbe([$this->path => $entry === 'serial' ? 1 : 0]);

        if ($entry === 'serial') {
            $stats = $this->service()->populateForMediaFileIds([42]);
        } else {
            [$result, $stats] = $this->applyPayload($this->service(), $this->payload());
            self::assertTrue($result->isFileInUseNoOp());
            // The pool's consumer logs what each payload returns.
            $result->log(new ResultHandler($this->spy), __METHOD__);
        }

        self::assertSame([[1, 1, 0, 0, 0], [], [], 1], [
            array_values($stats), $this->writes, $this->spy->messagesAt(LogLevel::Warning),
            count($this->heldFileLines(LogLevel::Verbose)),
        ]);
        self::assertSame(1, $this->fallbackCalls, 'The read itself ran, and failed.');
    }

    /** @return iterable<string, array{string}> */
    public static function readEntries(): iterable
    {
        yield 'serial' => ['serial'];
        yield 'pool payload' => ['payload'];
    }

    /**
     * On Windows a file a writer holds with share mode 0 runs no tool and gets no verdict or
     * warning, while a file this account is denied still gets both. MediaInfo answers
     * `media` null for a file it cannot open, which the replayed answer stands in for.
     */
    public function testOnWindowsAHeldFileIsSkippedAndADeniedFileStillGetsItsVerdict(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows refuses an open for another program\'s share mode.');
        }
        $this->heldFiles = new NativeHeldFileProbe(HostPlatform::Windows);
        $this->configureUnreadable('null media');
        $hold = WindowsFileHold::open($this->path);
        if ($hold === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        self::assertTrue($hold->isHeld(), 'The test could not hold the file.');

        $held = $this->service()->populateForMediaFileIds([42]);
        $heldState = [$this->commandCalls, $this->writes, $this->spy->messagesAt(LogLevel::Warning)];
        $hold->release();
        $deny = WindowsReadDeny::deny($this->path);
        self::assertInstanceOf(WindowsReadDeny::class, $deny, is_string($deny) ? $deny : '');
        self::assertFalse(@fopen($this->path, 'rb'), 'The deny did not refuse this account a read.');
        $denied = $this->service()->populateForMediaFileIds([42]);
        $deny->lift();
        $warnings = $this->spy->messagesAt(LogLevel::Warning);

        self::assertSame([[1, 1, 0, 0, 0], [0, [], []]], [array_values($held), $heldState]);
        self::assertSame([[1, 1, 0, 1, 0], 1, true, 1], [
            array_values($denied), $this->commandCalls, $this->writes[0]->general?->hasUnreadableMarker(), count($warnings),
        ]);
        self::assertStringStartsWith('MediaInfo could not read ' . $this->path . ': ', $warnings[0]);
    }

    /** A task asking for a held file's details fails it with one warning, and stores nothing. */
    public function testATaskAskingForAHeldFileFailsWithoutAVerdict(): void
    {
        $this->heldFiles = FixedHeldFileProbe::holding($this->path);

        $result = $this->service()->getMediaInfo($this->taskFile());

        self::assertSame([ResultStatus::Failure, ResultSubtype::FileSystemFailure, LogLevel::Warning, 0, []], [
            $result->getStatus(), $result->getSubtype(), $result->getLogLevel(), $this->commandCalls, $this->writes,
        ]);
        self::assertStringContainsString('another program has it open without sharing reads', $result->getMessage());
    }

    /**
     * The lines at `$level` that say a held file was skipped.
     *
     * @return list<string>
     */
    private function heldFileLines(LogLevel $level): array
    {
        return array_values(array_filter(
            $this->spy->messagesAt($level),
            static fn(string $message): bool => str_contains($message, 'another program has it open without sharing reads'),
        ));
    }

    /**
     * Makes the file's folder answer until the first read and then stay silent `$silences`
     * times at each ask, as a share that stops answering while a file is read. The pass asks
     * the folder before it stats the file everywhere but Windows, so a folder silent from the
     * start would be a share that never answered.
     */
    private function folderSilentFromTheRead(int $silences): void
    {
        $this->probe = $probe = new HeldPathAnswerProbe();
        $folder = dirname($this->path);
        $this->onRead = static function () use ($probe, $folder, $silences): void {
            $probe->hold($folder, $silences);
        };
    }

    /** Sets up one way mediainfo fails to read a file that is there. */
    private function configureUnreadable(string $case): void
    {
        // ffprobe refusing a file is a debug line, as FfprobeCommandRunner reports a non-zero exit.
        $this->fallbackResult = Result::invalidMetadataFailure('ffprobe read no content either', LogLevel::Debug);
        match ($case) {
            'timeout' => [$this->timedOut, $this->commandResult] = [true, Result::commandFailure('Command timed out after 45s')],
            'no media' => $this->output = $this->fixture('AdversarialParserInput/mediainfo/empty-object.json'),
            'no content' => $this->output = $this->fixture('Ffprobe/mediainfo-unreadable-mp3.json'),
            default => $this->output = $this->fixture('AdversarialParserInput/mediainfo/media-null.json'),
        };
    }

    /** Configures a failure at one dependency boundary. */
    private function configureFailure(string $case): void
    {
        switch ($case) {
            case 'empty': $this->output = '';
                break;
            case 'malformed': $this->output = '{broken';
                break;
            case 'truncated': $this->output = $this->fixture('AdversarialParserInput/mediainfo/truncated.json');
                break;
            case 'no media': $this->output = $this->fixture('AdversarialParserInput/mediainfo/empty-object.json');
                break;
            case 'null media': $this->output = $this->fixture('AdversarialParserInput/mediainfo/media-null.json');
                break;
            case 'scalar': $this->output = '42';
                break;
            case 'no general': $this->output = '{"media":{"track":[]}}';
                break;
            case 'gone': unlink($this->path);
                clearstatcache(true, $this->path);
                break;
            case 'command': $this->commandResult = Result::commandFailure('Probe fails');
                break;
            case 'write': $this->writeResult = Result::databaseFailure('Write fails');
                break;
            case 'untracked': $this->tracked = false;
                break;
            case 'cache': $this->cached = Result::databaseFailure('Cache read fails');
                break;
            case 'fetch': $this->fetchResult = Result::databaseFailure('Record read fails');
                break;
            case 'missing record': $this->fetchResult = Result::success();
                break;
            case 'missing stored general': $this->fetchResult = Result::successWithObject(new MediaInfoRecord());
                break;
        }
    }

    /**
     * A read a task's time limit ended says nothing about the file, so it is not read again and leaves
     * no verdict, and its failure still names the limit to the task.
     */
    public function testAReadATimeLimitEndedLeavesNoVerdict(): void
    {
        $stopped = Result::commandFailure('Not started, because the time limit per run passed')->withFailureReason(RunStop::TimeLimit);
        $this->timedOut = true;
        $this->commandResult = $stopped;

        $read = $this->service()->bringStoredUpToDate(42, $this->path);
        $inMemory = $this->service()->getMediaInfoForPathInMemory($this->path);
        $this->cached = Result::successWithObject(new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));
        $detailed = $this->service()->readDetailed(42, $this->path);

        self::assertSame([RunStop::TimeLimit, RunStop::TimeLimit, RunStop::TimeLimit], [WorkStops::in($read), WorkStops::in($inMemory), WorkStops::in($detailed)]);
        self::assertSame([3, [], []], [$this->commandCalls, $this->writes, $this->markedUnreadable]);
    }

    /** The first read ran out of its own time and the time limit ended the second, so the file is not the cause. */
    public function testASecondReadATimeLimitEndedLeavesNoVerdict(): void
    {
        $this->reads = [
            [Result::commandFailure('Command timed out after 45s'), true],
            [Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit), true],
        ];

        $read = $this->service()->bringStoredUpToDate(42, $this->path);

        self::assertSame([RunStop::TimeLimit, 2, []], [WorkStops::in($read), $this->commandCalls, $this->writes]);
    }

    /** The same holds for ffprobe, which reads a file MediaInfo found nothing in. */
    #[DataProvider('emptyAnswers')]
    public function testAnFfprobeReadATimeLimitEndedLeavesNoVerdict(string $case): void
    {
        $this->configureUnreadable($case);
        $this->fallbackResult = Result::commandFailure('ffprobe did not start')->withFailureReason(RunStop::TimeLimit);

        $read = $this->service()->bringStoredUpToDate(42, $this->path);

        self::assertSame([RunStop::TimeLimit, 1, []], [WorkStops::in($read), $this->fallbackCalls, $this->writes]);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyAnswers(): iterable
    {
        yield 'no media section' => ['no media'];
        yield 'a null media section' => ['null media'];
        yield 'a record that describes nothing' => ['no content'];
    }

    /**
     * A task reads a file it just wrote in memory and acts on what it reads, such as a delay it
     * expects to be gone, and nothing stores that read, so no later check could say it was a
     * fast one. It is always the detailed read, whatever a scan reads at.
     */
    public function testAReadInMemoryIsAlwaysTheDetailedRead(): void
    {
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $runner->method('output')->willReturnCallback(fn(): string => $this->output);

        $read = $this->serviceWith($runner)->getMediaInfoForPathInMemory($this->path);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([], array_values(array_filter($argv, static fn(string $argument): bool => str_starts_with($argument, '--ParseSpeed'))));
    }

    /** The detailed read replaces what a fast read stored and stamps the row as read in detail. */
    public function testADetailedReadReplacesAFastRowAndStampsItDetailed(): void
    {
        $this->cached = Result::successWithObject(new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));

        $read = $this->service()->readDetailed(42, $this->path);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($read->getValue());
        self::assertSame(1, $this->commandCalls);
        self::assertCount(1, $this->writes);
        self::assertSame(MediaInfoParseSpeed::detailed(), $this->writes[0]->general?->parseSpeed);
    }

    /** @return iterable<string, array{MediaInfoGeneral|null}> */
    public static function rowsWithNothingToRead(): iterable
    {
        yield 'a row read in detail' => [new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Standard)];
        yield 'a row no MediaInfo read wrote' => [new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska')];
        yield 'no row' => [null];
    }

    /** Only a row a fast read wrote is read in detail, so nothing else costs a read. */
    #[DataProvider('rowsWithNothingToRead')]
    public function testAFileWithoutAFastRowIsNotReadInDetail(?MediaInfoGeneral $stored): void
    {
        $this->cached = $stored === null ? Result::success() : Result::successWithObject($stored);

        $read = $this->service()->readDetailed(42, $this->path);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertFalse($read->getValue());
        self::assertSame([0, []], [$this->commandCalls, $this->writes]);
    }

    /** A detailed read the file itself fails keeps the fast row and marks it, so the background read leaves it alone. */
    public function testADetailedReadThatTheFileFailsKeepsTheFastRowAndMarksIt(): void
    {
        $this->cached = Result::successWithObject(new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));
        $this->configureUnreadable('no media');
        $read = $this->service()->readDetailed(42, $this->path);

        self::assertTrue($read->isFailure());
        self::assertStringContainsString('so the file keeps what the fast read found', $read->getMessage());
        self::assertSame([[], [42]], [$this->writes, $this->markedUnreadable]);
    }

    /** A tool that cannot run says nothing about the file, so the row gets no mark and is read again later. */
    public function testADetailedReadTheToolFailsMarksNothing(): void
    {
        $this->cached = Result::successWithObject(new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));
        $this->commandResult = Result::commandFailure('mediainfo is not installed');

        $read = $this->service()->readDetailed(42, $this->path);

        self::assertTrue($read->isFailure());
        self::assertSame([[], []], [$this->writes, $this->markedUnreadable]);
    }

    /**
     * The read that follows a task reads a file at a scan's level, and in detail when the caller
     * names the file as one whose replaced row was read in detail.
     */
    public function testARereadIsDetailedForTheFilesTheCallerNames(): void
    {
        $plain = $this->service()->populateForMediaFileIds([42]);
        $named = $this->service()->populateForMediaFileIds([42], null, null, [42]);
        $after = $this->service()->populateForMediaFileIds([42]);

        self::assertSame([1, 1, 1], [$plain['refreshed'], $named['refreshed'], $after['refreshed']]);
        self::assertSame(
            [MediaInfoParseSpeed::Fast, MediaInfoParseSpeed::detailed(), MediaInfoParseSpeed::Fast],
            array_map(static fn(MediaInfoRecord $record): ?MediaInfoParseSpeed => $record->general?->parseSpeed, $this->writes),
            'The named files are read in detail in that call only.',
        );
    }

    /** @return iterable<string, array{MediaInfoGeneral|null, bool}> */
    public static function storedRowsAndWhetherTheyAreDetailed(): iterable
    {
        yield 'a row read in detail' => [new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Standard), true];
        yield 'a row a fast read wrote' => [new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast), false];
        yield 'a row no MediaInfo read wrote' => [new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska'), false];
        yield 'no row' => [null, false];
    }

    #[DataProvider('storedRowsAndWhetherTheyAreDetailed')]
    public function testOnlyARowReadInDetailCountsAsReadInDetail(?MediaInfoGeneral $stored, bool $detailed): void
    {
        $this->cached = $stored === null ? Result::success() : Result::successWithObject($stored);

        self::assertSame($detailed, $this->service()->wasReadInDetail(42));
    }

    public function testAQuestionTheDatabaseDoesNotAnswerCountsAsNotReadInDetail(): void
    {
        $this->cached = Result::databaseFailure('database is locked');

        self::assertFalse($this->service()->wasReadInDetail(42));
    }

    /**
     * A detailed read given the scan's budget waits on a share that stopped answering for that
     * budget at most, counting the read the share held before it failed, and then gives the
     * share up: the file gets no mark, and a later file on the share is not read or stat'ed.
     * Without a budget a share silent through 50 asks was waited out, one file after another.
     */
    public function testADetailedReadGivesUpAShareThatStopsAnsweringWithinTheBudget(): void
    {
        $this->cached = Result::successWithObject(new MediaInfoGeneral(mediaFileId: 42, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Fast));
        $this->folderSilentFromTheRead(50);
        $this->configureUnreadable('timeout');
        $probe = $this->probe;
        self::assertInstanceOf(HeldPathAnswerProbe::class, $probe);
        $budget = new SilentShareBudget(mounts: [], asksBeforeStat: false);
        $service = $this->service();

        $first = $service->readDetailed(42, $this->path, $budget);
        $calls = $this->commandCalls;
        $second = $service->readDetailed(42, dirname($this->path) . '/second.mkv', $budget);

        self::assertSame(
            [true, true, 40, [], 1, $calls, true],
            [$first->isFailure(), $budget->holds($this->path), count($probe->silences), $this->markedUnreadable, $calls, $this->commandCalls, $second->isFailure()],
            'The share is given up after the 2 minute budget, which is 40 asks of 3 s, and the second file is not read.',
        );
    }

    /**
     * A task that installs a new file and writes its row while a detailed read of the old file
     * runs keeps its row, because the detailed read describes bytes that are no longer on disk.
     * The read counts the file as left, and the next run reads the new row if it is a fast one.
     */
    public function testADetailedReadKeepsTheRowATaskWroteWhileItRead(): void
    {
        $this->useRealRepository();
        $this->storeFastRow(42, (int) filesize($this->path), (int) filemtime($this->path));
        $this->cached = $this->repository->findGeneralByMediaFileId(42);
        $installed = 0;
        $this->onRead = function () use (&$installed): void {
            // The task installs its fixed file and writes the row of its own read of it.
            file_put_contents($this->path, 'the fixed file the task installed, longer than the original');
            touch($this->path, time() + 60);
            clearstatcache(true, $this->path);
            $installed = (int) filesize($this->path);
            $this->storeFastRow(42, $installed, (int) filemtime($this->path));
        };

        $read = $this->service()->readDetailed(42, $this->path);

        $stored = $this->repository->findGeneralByMediaFileId(42)->getValue();
        self::assertInstanceOf(MediaInfoGeneral::class, $stored);
        self::assertSame(
            [true, false, $installed, MediaInfoParseSpeed::Fast],
            [$read->isSuccess(), $read->getValue(), $stored->sourceSize, $stored->parseSpeed],
            'The row the task wrote is kept, and the detailed read of the old file is not stored.',
        );
    }

    /**
     * A detailed read that the file fails marks only the row it read, so a row a task wrote
     * for a new file meanwhile is read in detail by the next run.
     */
    public function testAFailedDetailedReadDoesNotMarkTheRowATaskWroteWhileItRead(): void
    {
        $this->useRealRepository();
        $this->storeFastRow(42, (int) filesize($this->path), (int) filemtime($this->path));
        $this->cached = $this->repository->findGeneralByMediaFileId(42);
        $this->configureUnreadable('no media');
        $this->onRead = function (): void {
            file_put_contents($this->path, 'the fixed file the task installed, longer than the original');
            touch($this->path, time() + 60);
            clearstatcache(true, $this->path);
            $this->storeFastRow(42, (int) filesize($this->path), (int) filemtime($this->path));
        };

        $read = $this->service()->readDetailed(42, $this->path);

        self::assertTrue($read->isFailure());
        $listed = $this->repository->fastReadMediaFileIds();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        self::assertSame([42], $listed->getValue(), 'The new row still waits for its detailed read.');
    }

    /** Replaces {@see $repository} with the real one over an in-memory database that holds file 42. */
    private function useRealRepository(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $statement = $this->db->prepare(
            "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (42, :path, 'movie.mkv', 'mkv', 1, 1, '2026-10-05 00:00:00')",
        );
        if ($statement === false) {
            $logger->error($this->db->lastErrorMsg());
            self::fail('The fixture statement cannot be prepared.');
        }
        $statement->bindValue(':path', $this->path, SQLITE3_TEXT);
        $statement->execute();
        $this->repository = new MediaInfoRepository(
            $main,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /** Stores the recorded read as a fast read of a file of `$size` bytes modified at `$mtime`. */
    private function storeFastRow(int $mediaFileId, int $size, int $mtime): void
    {
        /** @var array<string, mixed> $json */
        $json = json_decode($this->fixture('MediaInfo/truncated-matroska.json'), true, 512, JSON_THROW_ON_ERROR);
        $record = (new MediaInfoJsonParser($this->spy, new LanguageUtils(), new MusicTagNormalizer()))
            ->parse($json, $mediaFileId, $mtime, $size)
            ->withParseSpeed(MediaInfoParseSpeed::Fast);
        $stored = $this->repository->replaceRecord($record);
        self::assertTrue($stored->isSuccess(), $stored->getMessage());
    }

    /** Builds the real service with recorded command output and controlled repository outcomes. */
    private function service(): MediaInfoService
    {
        return $this->serviceWith(null);
    }

    /** The service over `$commands`, or over the runner that replays {@see $reads} when null. */
    private function serviceWith(?CommandRunner $commands): MediaInfoService
    {
        $logger = $this->spy;
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(1);
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturnCallback(function (): Result {
            $this->commandCalls++;
            if ($this->onRead !== null) {
                ($this->onRead)();
            }
            $read = array_shift($this->reads);
            if ($read === null) {
                return $this->commandResult;
            }
            $this->timedOut = $read[1];

            return $read[0];
        });
        $runner->method('output')->willReturnCallback(fn(): string => $this->output);
        $runner->method('timedOut')->willReturnCallback(fn(): bool => $this->timedOut);
        $fallback = self::createStub(FfprobeFallbackProber::class);
        $fallback->method('probe')->willReturnCallback(function (): Result {
            $this->fallbackCalls++;
            return $this->fallbackResult;
        });

        return new MediaInfoService(
            $this->clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            $logger,
            new ResultHandler($logger),
            $this->repository,
            new MediaInfoJsonParser($logger, new LanguageUtils(), new MusicTagNormalizer()),
            $commands ?? $runner,
            \Tests\Support\MediaInfo\MediaInfoReadPoolFactory::reading($config, $logger),
            ToolPaths::offPath(),
            $fallback,
            self::createStub(ScanExclusionPolicyFactory::class),
            new PathAnswerWait($this->probe, $logger),
            $this->heldFiles,
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    /**
     * Replays the worker consumer because the final pool cannot be doubled.
     * @param array<string, mixed> $payload
     * @return array{Result<mixed>, array<string, int>}
     */
    private function applyPayload(MediaInfoService $service, array $payload, bool $force = false): array
    {
        $stats = ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0];
        $method = new ReflectionMethod(MediaInfoService::class, 'applyPayloadPopulation');
        /** @var Result<mixed> $result */
        $result = $method->invokeArgs($service, [&$stats, $payload, $force]);
        return [$result, $stats];
    }

    /** @return array{status: string, mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int, mediainfoJson: string} */
    private function payload(): array
    {
        return ['status' => 'refreshed', 'mediaFileId' => 42, 'filePath' => $this->path,
            'sourceSize' => (int) filesize($this->path), 'sourceMtime' => (int) filemtime($this->path), 'mediainfoJson' => $this->output];
    }

    /** @return array{id: int, file_path: string, file_size: int, file_mtime: int} */
    private function row(): array
    {
        return ['id' => 42, 'file_path' => $this->path, 'file_size' => 1, 'file_mtime' => 1];
    }

    private function taskFile(): TaskRunFile
    {
        return self::createConfiguredStub(TaskRunFile::class, ['getRealPath' => $this->path]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/' . $name);
    }

    /** mediainfo opens no file whose name is not UTF-8, so ffprobe reads it, and a file with a plain name keeps the failure. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testATransientReadOfANameThatIsNotUtf8UsesTheFallback(): void
    {
        $this->output = $this->fixture('AdversarialParserInput/mediainfo/media-null.json');
        $this->fallbackResult = Result::successWithObject(new MediaInfoRecord(new MediaInfoGeneral(format: 'Matroska')));
        self::assertTrue($this->service()->getMediaInfoForPathInMemory($this->path)->isFailure());

        $odd = dirname($this->path) . "/Film \xE9.mkv";
        copy($this->path, $odd);
        $read = $this->service()->getMediaInfoForPathInMemory($odd);
        unlink($odd);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame('Matroska', $read->getValue()->general?->format);
    }
}
