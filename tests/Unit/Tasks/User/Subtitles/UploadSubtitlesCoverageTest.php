<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Files\UploadStaging;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionPipeline;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\UploadSubtitlesPlan;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/** Pins reviewed upload selection, staging, outcomes, and failure preservation. */
final class UploadSubtitlesCoverageTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private string $root;
    private string $video;
    private string $target;
    private LoggerInterface $logger;
    private ReceivedSubtitleStaging $staging;
    private ReceivedSubtitleFile $received;
    private TaskPlanRegistry $registry;
    private FileTransfer $transfer;
    private SubtitleConverterFactory $converters;
    private LiveFileRegistrar $registrar;
    private LibraryChangeBroadcaster $broadcaster;
    private TrashFileMover $trash;
    private WritePolicy $policy;
    /** @var array<string, mixed>|null */
    private ?array $videoRow;
    /** @var Result<never>|null The answer of a read of the video's row that the database did not give. */
    private ?Result $videoRead = null;
    /** @var list<string> */
    private array $libraryRoots;
    /** @var array<string, mixed> */
    private array $entry;
    private const string CONTENTS = "1\n00:00:01,000 --> 00:00:02,000\nReceived words.\n";

    /** Creates one reviewed upload beside a video in a disposable library. */
    protected function setUp(): void
    {
        $this->root = PathNormalizer::normalize($this->createTemporaryDirectory('upload-coverage'));
        AppDataRoot::setAppRootForTests($this->root . '/app');
        mkdir($this->root . '/library');
        $this->video = $this->root . '/library/Episode.mkv';
        $this->target = $this->root . '/library/Episode.en.srt';
        file_put_contents($this->video, 'original video bytes');
        $this->logger = self::createStub(LoggerInterface::class);
        $this->staging = new ReceivedSubtitleStaging(new UploadStaging($this->logger, \Tests\Support\FileTransferFactory::sameDevice()), $this->logger);
        $this->registry = new TaskPlanRegistry();
        $this->transfer = $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice());
        $this->converters = self::createStub(SubtitleConverterFactory::class);
        $this->registrar = self::createStub(LiveFileRegistrar::class);
        $this->broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $this->trash = self::createStub(TrashFileMover::class);
        $this->policy = FixedWritePolicy::readAndWrite();
        $this->videoRow = ['media_file_id' => 7, 'file_path' => $this->video, 'deleted_at' => null];
        $this->libraryRoots = [$this->root . '/library'];
        $this->receive('received.srt');
    }

    protected function tearDown(): void
    {
        AppDataRoot::resetForTests();
    }

    public function testAReceivedSubtitleCannotBeCutAwayFromItsVideo(): void
    {
        $this->plan();
        $task = $this->task(\Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen(dirname($this->target)) + 5));
        $result = $task->provideFiles(self::createStub(BatchProgressListener::class), null);
        self::assertSame([['skipped', 'The new name is too long']], self::rows($task, $result));
        self::assertFileDoesNotExist($this->target);
        self::assertSame('original video bytes', file_get_contents($this->video));
        self::assertTrue($this->staging->isComplete($this->received));
    }

    /** Creates complete received bytes and a matching reviewed entry. */
    private function receive(string $name): void
    {
        $handler = new ResultHandler($this->logger);
        $created = $this->staging->create('coverage-session', $name, strlen(self::CONTENTS), null)->log($handler, __METHOD__);
        if ($created->isFailure()) {
            self::fail($created->getMessage());
        }
        $this->received = $created->getValue();
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            self::fail('Cannot create the received subtitle fixture.');
        }
        try {
            fwrite($stream, self::CONTENTS);
            rewind($stream);
            $arrived = $this->staging->append('coverage-session', $this->received->id, 0, $stream, hash('crc32b', self::CONTENTS), strlen(self::CONTENTS))->log($handler, __METHOD__);
            if ($arrived->isFailure()) {
                self::fail($arrived->getMessage());
            }
        } finally {
            fclose($stream);
        }
        $this->entry = [
            'received_id' => $this->received->id, 'session_key' => $this->received->sessionKey,
            'source_name' => $name, 'source_size' => strlen(self::CONTENTS), 'source_sha256' => hash('sha256', self::CONTENTS),
            'video_id' => 7, 'video_path' => $this->video, 'target_name' => 'Episode.en.srt',
            'convert_to_srt' => false, 'on_conflict' => 'skip',
        ];
    }

    /**
     * Seeds reviewed entries with explicit completion notification choices.
     * @param list<array<string, mixed>>|null $entries
     */
    private function plan(bool $update = false, bool $notify = false, ?array $entries = null): void
    {
        $parsed = UploadSubtitlesPlan::fromArray(['version' => 1, 'entries' => $entries ?? [$this->entry], 'ask_connections_to_rescan' => $update || $notify])
            ->log(new ResultHandler($this->logger), __METHOD__);
        if ($parsed->isFailure()) {
            self::fail($parsed->getMessage());
        }
        $this->registry->initialize($parsed->getValue(), []);
    }

    /** Builds the task with real staging and file transfers under one disposable root. */
    private function task(?\App\Core\Files\LongNamePolicy $namePolicy = null): UploadSubtitles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('settingInt')->willReturn(0);
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray($this->libraryRoots));
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findMediaFileById')->willReturnCallback(fn(int $id): Result => $this->videoRead ?? FileRowLookup::found($id === 7 ? $this->videoRow : null));
        $media->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 41]));
        $lifecycle = self::createStub(MediaFileLifecycleRepository::class);
        $lifecycle->method('softDeleteFile')->willReturn(Result::successWithInt(1));
        return new UploadSubtitles(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $this->registry,
            $this->staging,
            new LibraryPathGuard($libraries, $this->logger, new ResultHandler($this->logger)),
            $this->policy,
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            $media,
            $lifecycle,
            $this->trash,
            $this->transfer,
            $this->converters,
            new TaskRunFileFactory(),
            $this->registrar,
            self::createStub(TitlePathResolver::class),
            self::createStub(LibraryRegistry::class),
            $this->broadcaster,
            namePolicy: $namePolicy ?? \Tests\Support\Config\FixedLongNameConfig::policy(),
        );
    }

    /** Pins plan selection and the declared upload defaults. */
    public function testUploadDeclaresPlanSelectionAndNoTaskOptions(): void
    {
        $attribute = (new \ReflectionClass(UploadSubtitles::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertSame(
            [['include_extensions' => [], 'check_file_use' => false, 'skip_processed' => false], [], false, true, UploadSubtitlesPlan::class, false],
            [$attribute->defaults, $attribute->optionsSchema, $attribute->sharedOptions, $attribute->requiresPlan, $attribute->planClass, $attribute->resolvesStaleTargets],
        );
    }

    /** Rejects uploads without a plan and files without an installed entry. */
    public function testMissingPlanReturnsNoFilesAndAnUninstalledItemFails(): void
    {
        $task = $this->task();
        self::assertSame([], $task->provideFiles(self::createStub(BatchProgressListener::class), null));
        $result = $task->processItem(new TaskRunFile($this->target));
        self::assertSame([true, ResultSubtype::LogicFailure, "The upload has no entry for this file\n" . PathNormalizer::forDisplay($this->target)], [$result->isFailure(), $result->getSubtype(), $result->getMessage()]);
    }

    /**
     * Each provided path's settled row as its resolution and summary, or null for a placed
     * file the run processes.
     *
     * @param list<string> $files
     * @return list<array{string, string}|null>
     */
    private static function rows(UploadSubtitles $task, array $files): array
    {
        return array_map(static function (string $file) use ($task): ?array {
            $outcome = $task->settledOutcome($file);
            return $outcome === null ? null : [$outcome->resolution->value, $outcome->report->summary ?? ''];
        }, $files);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedEntries(): iterable
    {
        $reasons = [
            'missing received' => 'The received file is gone',
            'name changed' => 'The received file changed after the review',
            'size changed' => 'The received file changed after the review',
            'hash changed' => 'The received file changed after the review',
            'incomplete' => 'The received file changed after the review',
            'missing video row' => 'The video moved or changed after the upload matched it',
            'video row read fails' => 'The database did not answer about the video, so the subtitle was not placed',
            'deleted video' => 'The video moved or changed after the upload matched it',
            'moved video' => 'The video moved or changed after the upload matched it',
            'missing video file' => 'The video moved or changed after the upload matched it',
            'outside library' => "The video's folder is outside every library or read-only",
            'read only' => "The video's folder is outside every library or read-only",
            'target directory' => "A folder has the subtitle's name",
            'missing replacement claim' => 'Could not claim the file it replaces',
            'copy failure' => 'Could not create a work folder beside the video',
            'temp directory blocked' => 'Could not create a work folder beside the video',
        ];
        foreach ($reasons as $reason => $summary) {
            yield $reason => [$reason, $summary];
        }
    }

    /** Refuses stale, incomplete, inaccessible, or unwritable reviewed entries, each with a row that says why. */
    #[DataProvider('refusedEntries')]
    public function testOnlyCurrentCompleteWritableReviewedEntriesInstall(string $reason, string $summary): void
    {
        switch ($reason) {
            case 'missing received': $this->entry['received_id'] = str_repeat('a', 32);
                break;
            case 'name changed': $this->entry['source_name'] = 'different.srt';
                break;
            case 'size changed': $this->entry['source_size'] = strlen(self::CONTENTS) + 1;
                break;
            case 'hash changed': $this->entry['source_sha256'] = str_repeat('a', 64);
                break;
            case 'incomplete': unlink(UploadStaging::markerPathFor($this->staging->pathFor($this->received)));
                break;
            case 'missing video row': $this->videoRow = null;
                break;
            case 'video row read fails': $this->videoRead = FileRowLookup::failed();
                break;
            case 'deleted video': $this->videoRow['deleted_at'] = '2026-10-06';
                break;
            case 'moved video': $this->videoRow['file_path'] = $this->root . '/moved.mkv';
                break;
            case 'missing video file': unlink($this->video);
                break;
            case 'outside library': $this->libraryRoots = [$this->root . '/elsewhere'];
                break;
            case 'read only': $this->policy = FixedWritePolicy::globallyReadOnly();
                break;
            case 'target directory': $this->entry['on_conflict'] = 'replace';
                mkdir($this->target);
                break;
            case 'missing replacement claim': $this->entry['on_conflict'] = 'replace';
                file_put_contents($this->target, 'old subtitle');
                break;
            case 'copy failure': $this->transfer = $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::readOnlyUnder($this->root . '/library'));
                break;
            case 'temp directory blocked': file_put_contents(dirname($this->target) . '/.tmp', 'blocked');
                break;
        }
        $this->plan();
        $this->registrar = $this->createMock(LiveFileRegistrar::class);
        $this->registrar->expects(self::never())->method('register');
        $this->broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $this->broadcaster->expects(self::never())->method('afterCopy');
        $task = $this->task();
        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);
        $task->afterRun();

        self::assertSame([$this->target], $files, 'the unplaced upload keeps a row under the name it would have taken');
        self::assertSame([['failed', $summary]], self::rows($task, $files));
        self::assertSame(self::CONTENTS, file_get_contents($this->staging->pathFor($this->received)));
        if ($reason !== 'missing video file') {
            self::assertSame('original video bytes', file_get_contents($this->video));
        }
    }

    /** Skips an intentional conflict with its reason, without replacing the existing subtitle. */
    public function testConflictSkipDiscardsReceivedBytesAndPreservesTheExistingSubtitle(): void
    {
        file_put_contents($this->target, 'old subtitle');
        $this->plan();
        $task = $this->task();
        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);

        self::assertSame([[$this->target], 'old subtitle'], [$files, file_get_contents($this->target)]);
        $outcome = $task->settledOutcome($this->target);
        self::assertSame(['skipped', 'A file named Episode.en.srt exists'], [$outcome?->resolution->value, $outcome?->report?->summary]);
        self::assertSame('Uploaded file: received.srt', $outcome?->report?->details[0]->text);
        self::assertNull($task->settledOutcome($this->target), 'a row is handed out once');
        self::assertFileDoesNotExist($this->staging->pathFor($this->received));
    }

    /** Classifies each entry independently after an intentional conflict skip. */
    public function testASkippedEntryDoesNotTurnTheNextFailureIntoASkip(): void
    {
        file_put_contents($this->target, 'old subtitle');
        $missing = $this->entry;
        $missing['received_id'] = str_repeat('a', 32);
        $missing['target_name'] = 'Episode.es.srt';
        $this->plan(entries: [$this->entry, $missing]);
        $task = $this->task();

        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);

        self::assertSame('old subtitle', file_get_contents($this->target));
        self::assertSame([['skipped', 'A file named Episode.en.srt exists'], ['failed', 'The received file is gone']], self::rows($task, $files));
    }

    /** Declares the installed subtitle and clears prior entries before another run. */
    public function testSuccessfulUploadDeclaresItsIndependentOutputAndResetsBeforeAnotherRun(): void
    {
        $this->plan(true, false);
        $this->registrar = $this->createMock(LiveFileRegistrar::class);
        $this->registrar->expects(self::once())->method('register')->with($this->target);
        $this->broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $this->broadcaster->expects(self::once())->method('afterCopy')->with([$this->target], true);
        $task = $this->task();
        self::assertSame([$this->target], $task->provideFiles(self::createStub(BatchProgressListener::class), null));
        $result = $task->processItem(new TaskRunFile($this->target));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(
            [true, $this->target, OutputKind::AddIndependent],
            [$outcome->changed, $outcome->outputs[0]->path, $outcome->outputs[0]->kind],
        );
        self::assertSame([self::CONTENTS, 'original video bytes', false], [file_get_contents($this->target), file_get_contents($this->video), file_exists($this->staging->pathFor($this->received))]);
        $task->afterRun();
        $this->plan(false, true);
        $again = $task->provideFiles(self::createStub(BatchProgressListener::class), null);
        self::assertSame([['failed', 'The received file is gone']], self::rows($task, $again), 'the second run finds the received file used up');
        self::assertSame(ResultSubtype::LogicFailure, $task->processItem(new TaskRunFile($this->target))->getSubtype());
        $task->afterRun();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function conversionCases(): iterable
    {
        yield 'vtt' => ['vtt', false];
        yield 'ass' => ['ass', false];
        yield 'ssa' => ['ssa', false];
        yield 'conversion failure' => ['vtt', true];
    }

    /** Converts only sibling scratch files and cleans both possible temporary outputs. */
    #[DataProvider('conversionCases')]
    public function testConversionUsesOnlyScratchFilesBesideTheVideo(string $extension, bool $fails): void
    {
        $this->receive('received.' . $extension);
        $this->entry['convert_to_srt'] = true;
        $this->plan();
        $input = dirname($this->video) . '/.tmp/.received-' . $this->received->id . '.' . ($extension === 'ssa' ? 'ass' : $extension) . '.tabularr-part';
        $output = dirname($this->video) . '/.tmp/.received-' . $this->received->id . '.srt.tabularr-part';
        $pipeline = $this->createMock(SubtitleConversionPipeline::class);
        $pipeline->expects(self::once())->method('convertSubtitle')
            ->with(self::callback(static fn(SubtitleFile $file): bool => PathNormalizer::normalize($file->getRealPath()) === $input))
            ->willReturnCallback(static function (SubtitleFile $file) use ($output, $fails): Result {
                file_put_contents($output, 'converted subtitle');
                return $fails ? Result::parsingFailure('converter failed') : Result::success();
            });
        $this->converters = $this->createMock(SubtitleConverterFactory::class);
        $this->converters->expects(self::exactly($extension === 'vtt' ? 1 : 0))->method('createVttToSrtConverter')->willReturn($pipeline);
        $this->converters->expects(self::exactly($extension === 'vtt' ? 0 : 1))->method('createAssToSrtConverter')->willReturn($pipeline);
        $task = $this->task();

        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);
        self::assertSame([$this->target], $files);
        self::assertSame([$fails ? ['failed', 'Could not convert the received file to SRT'] : null], self::rows($task, $files));
        self::assertSame([false, false, false, 'original video bytes'], [file_exists($input), file_exists($output), is_dir(dirname($input)), file_get_contents($this->video)]);
        if ($fails) {
            self::assertSame([false, self::CONTENTS], [file_exists($this->target), file_get_contents($this->staging->pathFor($this->received))]);
        } else {
            self::assertSame(['converted subtitle', false], [file_get_contents($this->target), file_exists($this->staging->pathFor($this->received))]);
        }
    }

    /** Preserves a competing upload that takes the destination during staging. */
    public function testAnInstallRacePreservesTheOtherSubtitleAndReceivedBytes(): void
    {
        $this->plan();
        $real = $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice());
        $this->transfer = $this->createMock(FileTransfer::class);
        $this->transfer->method('createDirectory')->willReturnCallback($real->createDirectory(...));
        $this->transfer->method('roomToCopyAll')->willReturnCallback($real->roomToCopyAll(...));
        $this->transfer->expects(self::once())->method('copy')->willReturnCallback(function (string $source, string $destination, TransferOptions $options) use ($real): Result {
            $copied = $real->copy($source, $destination, $options);
            file_put_contents($this->target, 'other upload');
            return $copied;
        });
        $this->transfer->expects(self::never())->method('rename');
        $task = $this->task();

        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);
        self::assertSame(['other upload', self::CONTENTS], [file_get_contents($this->target), file_get_contents($this->staging->pathFor($this->received))]);
        self::assertSame([['failed', 'Another file took the name during the upload']], self::rows($task, $files));
    }

    /** @return iterable<string, array{string, string}> */
    public static function replacementFailures(): iterable
    {
        yield 'claim' => ['claim', 'Could not claim the file it replaces'];
        yield 'trash resolution' => ['trash resolution', 'Could not move the replaced subtitle to the trash'];
        yield 'trash move' => ['trash move', 'Could not move the replaced subtitle to the trash'];
        yield 'install' => ['install', 'Could not place the subtitle'];
    }

    /** Releases replacement claims and restores the old subtitle after installation fails. */
    #[DataProvider('replacementFailures')]
    public function testFailedReplacementReleasesItsClaimAndPreservesTheOldSubtitle(string $stage, string $summary): void
    {
        file_put_contents($this->target, 'old subtitle');
        $trashPath = $this->root . '/trash/old.srt';
        mkdir(dirname($trashPath));
        $this->entry['on_conflict'] = 'replace';
        $this->plan();
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->with(9, 41, $this->target)
            ->willReturn($stage === 'claim' ? Result::databaseFailure('claim failed') : Result::successWithBool(true));
        $queue->expects(self::exactly($stage === 'claim' ? 0 : 1))->method('releaseFileClaim')->with(9, 41, $this->target)->willReturn(Result::successWithInt(1));
        $claim = new FileMutationClaim($queue, $this->logger, 9, new TaskDeadline(new SettableMonotonicClock()));
        $this->trash = $this->createMock(TrashFileMover::class);
        $this->trash->expects(self::exactly($stage === 'claim' ? 0 : 1))->method('resolveTarget')->with($this->target)
            ->willReturn($stage === 'trash resolution' ? Result::fileSystemFailure('trash unavailable') : Result::successWithString($trashPath));
        $this->trash->expects(self::exactly(in_array($stage, ['trash move', 'install'], true) ? 1 : 0))->method('moveToTrash')
            ->with($this->target, $trashPath)->willReturnCallback(static function (string $from, string $to) use ($stage): Result {
                if ($stage === 'trash move') {
                    return Result::fileSystemFailure('trash move failed');
                }
                rename($from, $to);
                return Result::success();
            });
        if ($stage === 'install') {
            $real = $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice());
            $this->transfer = $this->createMock(FileTransfer::class);
            $this->transfer->method('createDirectory')->willReturnCallback($real->createDirectory(...));
            $this->transfer->method('roomToCopyAll')->willReturnCallback($real->roomToCopyAll(...));
            $this->transfer->expects(self::once())->method('copy')->willReturnCallback($real->copy(...));
            $this->transfer->expects(self::once())->method('rename')->willReturn(Result::fileSystemFailure('install failed'));
            $this->transfer->expects(self::once())->method('move')->with($trashPath, $this->target, self::callback(static fn(TransferOptions $options): bool => $options->label === 'subtitle-upload-restore'))
                ->willReturnCallback($real->move(...));
        }
        $task = $this->task();

        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), $claim);
        self::assertSame(['old subtitle', self::CONTENTS, false], [file_get_contents($this->target), file_get_contents($this->staging->pathFor($this->received)), file_exists($trashPath)]);
        self::assertSame([['failed', $summary]], self::rows($task, $files));
    }

    /** A policy added after the launch keeps the old subtitle, and the upload is skipped with its name. */
    public function testAProtectedSubtitleIsNeverReplaced(): void
    {
        file_put_contents($this->target, 'old subtitle');
        $this->entry['on_conflict'] = 'replace';
        $this->plan();
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($this->target);
        $this->titleTagPolicies = $fixture->service;
        $task = $this->task();

        $files = $task->provideFiles(self::createStub(BatchProgressListener::class), null);

        self::assertSame('old subtitle', file_get_contents($this->target));
        self::assertSame([['skipped', 'Protected by the safety policy "Keep it"']], self::rows($task, $files));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'new' => ['new', 'Uploaded Episode.en.srt', false];
        yield 'keep both' => ['keep-both', 'Uploaded Episode.1.en.srt', false];
        yield 'replace' => ['replace', 'Uploaded Episode.en.srt', false];
        yield 'missing entry' => ['missing', 'The upload has no entry for this file', true];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $failure): void
    {
        if (in_array($path, ['keep-both', 'replace'], true)) {
            file_put_contents($this->target, 'old subtitle');
            $this->entry['on_conflict'] = $path === 'replace' ? 'replace' : 'keep_both';
        }
        $claim = null;
        if ($path === 'replace') {
            $trash = self::createStub(TrashFileMover::class);
            $this->trash = $trash;
            $trashPath = $this->root . '/replaced.srt';
            $trash->method('resolveTarget')->willReturn(Result::successWithString($trashPath));
            $trash->method('moveToTrash')->willReturnCallback(static function (string $from, string $to): Result {
                rename($from, $to);
                return Result::success();
            });
            $queue = self::createStub(TaskQueueRepository::class);
            $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
            $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
            $claim = new FileMutationClaim($queue, $this->logger, 9, new TaskDeadline(new SettableMonotonicClock()));
        }
        $this->plan();
        $task = $this->task();
        $source = $this->target;
        if (!$failure) {
            $files = $task->provideFiles(self::createStub(BatchProgressListener::class), $claim);
            self::assertCount(1, $files);
            $source = $files[0];
        }
        $result = $task->processItem(new TaskRunFile($source));
        $changed = true;
        $dry = false;
        $tags = [];

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);

        $detail = $path === 'replace' ? 'Replaced Episode.en.srt' : ($path === 'keep-both' ? 'Kept both' : null);
        self::assertSame($detail, $outcome->report->details[0]->text ?? null);
        self::assertStringEqualsFile($source, self::CONTENTS);
    }

}
