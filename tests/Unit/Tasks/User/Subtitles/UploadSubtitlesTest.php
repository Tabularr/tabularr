<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\AppDataRoot;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Access\LibraryPathGuard;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Conversion\AssToSrtPolicy;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverterFactory;
use App\MediaProcessing\Subtitles\Conversion\VttToSrtPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\UploadSubtitleEntry;
use App\Tasks\Plans\UploadSubtitlesPlan;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

final class UploadSubtitlesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        AppDataRoot::resetForTests();
    }

    public function testKeepBothPlacesTheCounterBeforeLanguageAndType(): void
    {
        $folder = $this->createTemporaryDirectory('subtitle-keep-both');
        $stem = 'Episode S01E04';
        file_put_contents($folder . '/' . $stem . '.en.forced.srt', 'first');
        file_put_contents($folder . '/' . $stem . '.1.en.forced.srt', 'second');
        $entry = new UploadSubtitleEntry(
            'id',
            'session',
            'received.srt',
            10,
            'hash',
            7,
            $folder . '/' . $stem . '.mkv',
            $stem . '.en.forced.srt',
            false,
            'keep_both',
        );

        self::assertSame($folder . '/' . $stem . '.2.en.forced.srt', UploadSubtitles::keepBothPath($entry));
    }

    public function testReplaceMovesTheOldFileToTrashBeforeRegisteringTheNewOne(): void
    {
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $run = $this->replacingRun(FileRowLookup::found(['media_file_id' => 41]), $lifecycle, $registrar);
        $lifecycle->expects(self::once())->method('softDeleteFile')
            ->with(41, self::anything(), DeleteReason::UPLOAD_REPLACED, $run['trash'])->willReturn(\App\Core\Models\Result::successWithInt(1));
        $registrar->expects(self::once())->method('register')->with($run['target']);

        $files = $run['task']->provideFiles(self::createStub(BatchProgressListener::class), $run['claim']);

        self::assertSame([$run['target']], $files);
        self::assertSame($run['contents'], file_get_contents($files[0]));
        self::assertSame('old subtitle', file_get_contents($run['trash']));
        self::assertFalse($run['staging']->find($run['received']->sessionKey, $run['received']->id)->isSuccess());
    }

    /**
     * The received file's copy beside the video asks that disk for its room, as every output asks,
     * so a disk without it places nothing, keeps the old subtitle, and the row says why.
     */
    public function testADiskWithoutRoomBesideTheVideoPlacesNothingAndSaysWhy(): void
    {
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $run = $this->replacingRun(FileRowLookup::found(['media_file_id' => 41]), $lifecycle, self::createStub(LiveFileRegistrar::class), 10.0);

        $files = $run['task']->provideFiles(self::createStub(BatchProgressListener::class), $run['claim']);

        self::assertSame('old subtitle', file_get_contents($run['target']));
        $row = $run['task']->settledOutcome($files[0]);
        self::assertNotNull($row);
        self::assertStringContainsString('has 10 B free, less than the ', (string) $row->report?->summary);
        self::assertStringContainsString('Episode S01E04.en.srt needs, so it was not written.', (string) $row->report?->summary);
    }

    /** A replaced file the library does not list has no row to keep its trash path, so the item records the copy. */
    public function testAReplacedFileTheLibraryDoesNotListIsRecordedOnTheItem(): void
    {
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $run = $this->replacingRun(FileRowLookup::found(null), $lifecycle, self::createStub(LiveFileRegistrar::class));
        $files = $run['task']->provideFiles(self::createStub(BatchProgressListener::class), $run['claim']);
        $item = new TaskRunFile($files[0]);

        self::assertTrue($run['task']->processItem($item)->isSuccess());

        self::assertSame([[
            'role' => 'replaced', 'filename' => $run['trash'], 'track' => null, 'original_path' => $run['target'], 'track_info' => null,
        ]], $item->getItemDataValue('__trash_files'));
    }

    /**
     * A subtitle that would replace a file whose row the database did not answer about is not
     * placed, because the replaced file would go to the trash with its row still live.
     */
    public function testAReplaceWhoseRowReadFailsLeavesTheOldSubtitleInPlace(): void
    {
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('softDeleteFile');
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::never())->method('register');
        $run = $this->replacingRun(FileRowLookup::failed(), $lifecycle, $registrar);

        $files = $run['task']->provideFiles(self::createStub(BatchProgressListener::class), $run['claim']);

        // The file is still listed, so the run reports why it was not placed.
        self::assertSame([[$run['target']], 'old subtitle', false], [$files, file_get_contents($run['target']), is_file($run['trash'])]);
    }

    /**
     * One received subtitle whose plan replaces `Episode S01E04.en.srt`, with the answer of the
     * read of the replaced file's row.
     *
     * @param Result<array<string, mixed>|null> $replacedRow
     * @return array{task: UploadSubtitles, claim: FileMutationClaim, target: string, trash: string, contents: string, staging: ReceivedSubtitleStaging, received: \App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile}
     */
    private function replacingRun(Result $replacedRow, MediaFileLifecycleRepository $lifecycle, LiveFileRegistrar $registrar, ?float $free = null): array
    {
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('received-install'));
        AppDataRoot::setAppRootForTests($root . '/app');
        $folder = $root . '/library/Show';
        mkdir($folder, 0777, true);
        $video = $folder . '/Episode S01E04.mkv';
        file_put_contents($video, 'video');
        $target = $folder . '/Episode S01E04.en.srt';
        file_put_contents($target, 'old subtitle');
        $trashPath = $root . '/trash/replaced.srt';
        mkdir(dirname($trashPath));
        $contents = "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n";
        $logger = self::createStub(LoggerInterface::class);
        $staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
        $created = $staging->create('browser-session', 'Episode.S01E04.en.srt', strlen($contents), null);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $received = $created->getValue();
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);
        $arrived = $staging->append('browser-session', $received->id, 0, $stream, hash('crc32b', $contents), strlen($contents));
        fclose($stream);
        self::assertTrue($arrived->isSuccess(), $arrived->getMessage());

        $planResult = UploadSubtitlesPlan::fromArray([
            'version' => 1,
            'entries' => [[
                'received_id' => $received->id,
                'session_key' => $received->sessionKey,
                'source_name' => $received->name,
                'source_size' => $received->size,
                'source_sha256' => hash('sha256', $contents),
                'video_id' => 4,
                'video_path' => $video,
                'target_name' => 'Episode S01E04.en.srt',
                'convert_to_srt' => false,
                'on_conflict' => 'replace',
            ]],
        ]);
        self::assertTrue($planResult->isSuccess(), $planResult->getMessage());
        $registry = new TaskPlanRegistry();
        $registry->initialize($planResult->getValue(), []);

        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('settingInt')->willReturn(5);
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$root . '/library']));
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findMediaFileById')->willReturn(Result::successWithArray(['media_file_id' => 4, 'file_path' => $video, 'deleted_at' => null]));
        $media->method('findLiveFileByPath')->willReturn($replacedRow);
        $trash = self::createStub(TrashFileMover::class);
        $trash->method('resolveTarget')->willReturn(Result::successWithString($trashPath));
        $trash->method('moveToTrash')->willReturnCallback(static function (string $from, string $to): Result {
            rename($from, $to);
            return Result::success();
        });
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $claim = new FileMutationClaim($queue, $logger, 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()), 1000);
        $task = new UploadSubtitles(
            $config,
            $logger,
            new ResultHandler($logger),
            $registry,
            $staging,
            new LibraryPathGuard($libraryRepository, $logger, new ResultHandler($logger)),
            FixedWritePolicy::readAndWrite(),
            TitleTagPolicyFixture::unprotected(),
            $media,
            $lifecycle,
            $trash,
            $this->guardedTransfer(sys_get_temp_dir(), $free === null ? FileTransferFactory::sameDevice() : FileTransferFactory::sameDeviceWithFreeSpace($free)),
            self::createStub(SubtitleConverterFactory::class),
            self::createStub(TaskRunFileFactory::class),
            $registrar,
            self::createStub(TitlePathResolver::class),
            self::createStub(LibraryRegistry::class),
            self::createStub(LibraryChangeBroadcaster::class),
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
        );

        return ['task' => $task, 'claim' => $claim, 'target' => $target, 'trash' => $trashPath, 'contents' => $contents, 'staging' => $staging, 'received' => $received];
    }

    public function testTheSevenSelectedMockupFilesInstallWithTheirVideoNames(): void
    {
        $root = PathNormalizer::normalize($this->createTemporaryDirectory('received-season'));
        AppDataRoot::setAppRootForTests($root . '/app');
        $library = $root . '/library';
        mkdir($library);
        $videos = [];
        foreach ([3 => "The Keeper's Log", 4 => 'The Tide Table', 5 => 'Fog Signal', 7 => 'Undertow', 8 => 'Landfall'] as $episode => $title) {
            $videos[$episode] = sprintf('%s/Harbor Lights - S01E%02d - %s [WEBDL-1080p].mkv', $library, $episode, $title);
            file_put_contents($videos[$episode], 'video');
        }
        $existing = substr($videos[7], 0, -4) . '.en.srt';
        file_put_contents($existing, 'old subtitle');
        $logger = self::createStub(LoggerInterface::class);
        $staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
        $srt = "1\n00:00:01,000 --> 00:00:02,500\nHello there.\n";
        $ass = "[Script Info]\nTitle: Test\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,{\\i1}Hello{\\i0} there\n";
        $files = [
            ['Harbor Lights 1x03 [English].srt', 3, 'en.srt', false, 'skip', $srt],
            ['Harbor.Lights.S01E04.English.SDH.srt', 4, 'en.sdh.srt', false, 'skip', $srt],
            ['harbor lights ep 5.ass', 5, 'en.srt', true, 'skip', $ass],
            ['Harbor.Lights.S01E07.eng.srt', 7, 'en.srt', false, 'keep_both', $srt],
            ['HL_07_forced.srt', 7, 'en.forced.srt', false, 'skip', $srt],
            ['harbor.lights.s01e08.spa.srt', 8, 'es.srt', false, 'skip', $srt],
            ['subs_final.srt', 8, 'pt.srt', false, 'skip', $srt],
        ];
        $entries = [];
        foreach ($files as [$name, $episode, $suffix, $convert, $conflict, $contents]) {
            $created = $staging->create('browser-session', $name, strlen($contents), null);
            self::assertTrue($created->isSuccess(), $created->getMessage());
            $received = $created->getValue();
            $stream = fopen('php://memory', 'r+b');
            self::assertIsResource($stream);
            fwrite($stream, $contents);
            rewind($stream);
            $arrived = $staging->append('browser-session', $received->id, 0, $stream, hash('crc32b', $contents), strlen($contents));
            fclose($stream);
            self::assertTrue($arrived->isSuccess(), $arrived->getMessage());
            $entries[] = [
                'received_id' => $received->id,
                'session_key' => $received->sessionKey,
                'source_name' => $name,
                'source_size' => strlen($contents),
                'source_sha256' => hash('sha256', $contents),
                'video_id' => $episode,
                'video_path' => $videos[$episode],
                'target_name' => substr(basename($videos[$episode]), 0, -4) . '.' . $suffix,
                'convert_to_srt' => $convert,
                'on_conflict' => $conflict,
            ];
        }
        $planResult = UploadSubtitlesPlan::fromArray(['version' => 1, 'entries' => $entries]);
        self::assertTrue($planResult->isSuccess(), $planResult->getMessage());
        $registry = new TaskPlanRegistry();
        $registry->initialize($planResult->getValue(), []);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$library]));
        $media = self::createStub(MediaFileRepository::class);
        $media->method('findMediaFileById')->willReturnCallback(
            static fn(int $id): Result => FileRowLookup::found(isset($videos[$id])
                ? ['media_file_id' => $id, 'file_path' => $videos[$id], 'deleted_at' => null]
                : null),
        );
        $registrar = $this->createMock(LiveFileRegistrar::class);
        $registrar->expects(self::exactly(7))->method('register');
        $stringUtils = new StringUtils($logger);
        $lineFactory = new SubtitleLineFactory();
        $srtParsing = new SrtParsingRule($logger, $lineFactory, $stringUtils);
        $converter = new SubtitleConverterFactory(
            $logger,
            new ResultHandler($logger),
            new SubtitleFileReader($logger, new SubtitleTextNormalizer($logger)),
            new AssParsingRule($lineFactory, $stringUtils),
            new AssToSrtPolicy(),
            new SrtFormattingPolicy($logger, $stringUtils),
            new VttParsingRule($srtParsing, new ResultHandler($logger)),
            new VttToSrtPolicy(),
            new CueTextCorrector($logger),
            \Tests\Support\FileTransferFactory::sameDevice(),
        );
        $task = new UploadSubtitles(
            $config,
            $logger,
            new ResultHandler($logger),
            $registry,
            $staging,
            new LibraryPathGuard($libraryRepository, $logger, new ResultHandler($logger)),
            FixedWritePolicy::readAndWrite(),
            TitleTagPolicyFixture::unprotected(),
            $media,
            self::createStub(MediaFileLifecycleRepository::class),
            self::createStub(TrashFileMover::class),
            $this->guardedTransfer(sys_get_temp_dir(), FileTransferFactory::sameDevice()),
            $converter,
            new TaskRunFileFactory(),
            $registrar,
            self::createStub(TitlePathResolver::class),
            self::createStub(LibraryRegistry::class),
            self::createStub(LibraryChangeBroadcaster::class),
            namePolicy: \Tests\Support\Config\FixedLongNameConfig::policy(),
        );

        $installed = $task->provideFiles(self::createStub(BatchProgressListener::class), null);

        self::assertCount(7, $installed);
        self::assertSame('old subtitle', file_get_contents($existing));
        self::assertContains(substr($videos[7], 0, -4) . '.1.en.srt', $installed);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,500\n<i>Hello</i> there\n", file_get_contents(substr($videos[5], 0, -4) . '.en.srt'));
        foreach ($installed as $path) {
            self::assertFileExists($path);
        }
    }
}
