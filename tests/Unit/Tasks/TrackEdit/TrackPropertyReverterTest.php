<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Config\Cli\RunOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Restore\FileRestoreService;
use App\Library\Scanner\EdgeHashReader;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackPropertyRevert;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Tasks\TrackEdit\TrackRevertRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/** A record writes back only over the file its edit left, and a new library row holds the result. */
final class TrackPropertyReverterTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private const string PATH = '/media/Show/a.mkv';

    private TrackRevertRepository&Stub $reverts;
    private MediaFileRepository&Stub $files;
    private TrackPropertyRecorder&Stub $recorder;
    private WritePolicy $writePolicy;

    protected function setUp(): void
    {
        $this->reverts = self::createStub(TrackRevertRepository::class);
        $this->files = self::createStub(MediaFileRepository::class);
        $this->recorder = self::createStub(TrackPropertyRecorder::class);
        $this->writePolicy = FixedWritePolicy::readAndWrite();

        $this->reverts->method('find')->willReturnCallback(static fn(): Result => Result::successWithArray([
            'output_media_file_id' => 8, 'revert_json' => (string) json_encode(self::record()->toArray()),
        ]));
        $this->reverts->method('delete')->willReturn(Result::success());
        $this->recorder->method('fileStat')->willReturn(['size' => 100, 'mtime' => 200]);
    }

    public function testAVersionWithNoRecordChecksAsNone(): void
    {
        $reverts = self::createStub(TrackRevertRepository::class);
        $reverts->method('find')->willReturn(Result::success());
        $this->reverts = $reverts;

        self::assertFalse($this->reverter()->check(5)->hasRecord);
    }

    public function testAFailedReadOfTheRecordChecksAsNone(): void
    {
        $reverts = self::createStub(TrackRevertRepository::class);
        $reverts->method('find')->willReturn(Result::databaseFailure('locked'));
        $this->reverts = $reverts;

        self::assertFalse($this->reverter()->check(5)->hasRecord);
    }

    public function testADamagedRecordChecksAsNoneAndWarns(): void
    {
        $reverts = self::createStub(TrackRevertRepository::class);
        $reverts->method('find')->willReturn(Result::successWithArray(['output_media_file_id' => 8, 'revert_json' => '{']));
        $this->reverts = $reverts;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertFalse($this->reverter(logger: $logger)->check(5)->hasRecord);
    }

    /** An output the database did not answer about is refused for that reason, not as replaced. */
    public function testAnOutputReadThatFailsIsRefusedAsTheDatabaseNotAnswering(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->files->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        $check = $this->reverter()->check(5);

        self::assertSame([true, true], [$check->hasRecord, str_starts_with($check->refusal ?? '', 'The database did not answer')]);
    }

    public function testAnOutputALaterVersionReplacedIsRefused(): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(8, '2026-11-05 00:00:00')));

        $check = $this->reverter()->check(5);

        self::assertTrue($check->hasRecord);
        self::assertSame('A later version replaced the file this edit made, so its track properties cannot be written back.', $check->refusal);
    }

    public function testAnOutputRowThatIsGoneIsRefused(): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(null));

        self::assertNotNull($this->reverter()->check(5)->refusal);
    }

    /** Writing track properties back changes the file, so a policy that blocks changes refuses it. */
    public function testAProtectedFileIsRefusedAndAPolicyOnRemovalsLetsItThrough(): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(8)));
        $removals = new TitleTagPolicyFixture();
        $removals->protect(self::file(8)->filePath, 'protect_destructive');
        $this->titleTagPolicies = $removals->service;
        self::assertStringNotContainsString('safety policy', (string) $this->reverter()->check(5)->refusal);

        $changes = new TitleTagPolicyFixture();
        $changes->protect(self::file(8)->filePath);
        $this->titleTagPolicies = $changes->service;
        self::assertSame('The safety policy "Keep it" protects the file, so its track properties cannot be written back.', $this->reverter()->check(5)->refusal);
    }

    public function testALibraryThatRefusesWritesRefusesWithItsOwnReason(): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(8)));
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        self::assertStringContainsString(NameMark::fromStars('*Library Access* is read only'), (string) $this->reverter()->check(5)->refusal);
    }

    /** @param array{size: int, mtime: int}|null $stat */
    #[DataProvider('changedStats')]
    public function testAFileThatHasChangedSinceTheEditIsRefused(?array $stat): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(8)));
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('fileStat')->willReturn($stat);
        $this->recorder = $recorder;

        self::assertSame('The file has changed since this edit, so its track properties cannot be written back.', $this->reverter()->check(5)->refusal);
    }

    /** @return array<string, array{array{size: int, mtime: int}|null}> */
    public static function changedStats(): array
    {
        return [
            'missing'   => [null],
            'size'      => [['size' => 101, 'mtime' => 200]],
            'date'      => [['size' => 100, 'mtime' => 201]],
        ];
    }

    public function testAnUntouchedFileChecksAsReady(): void
    {
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(8)));

        $check = $this->reverter()->check(5);

        self::assertNull($check->refusal);
        self::assertSame(5, $check->versionId);
        self::assertSame(8, $check->output?->id);
    }

    public function testARefusedCheckRevertsToAFailureCarryingItsReason(): void
    {
        $result = $this->reverter()->revert(TrackRevertCheck::refused('Because.'));

        self::assertTrue($result->isFailure());
        self::assertSame('Because.', $result->getMessage());
    }

    /** The size and date cannot see a property another program rewrote and dated back. */
    public function testAFileHoldingOtherValuesIsRefusedBeforeAnyWrite(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(['1' => ['title' => 'Someone else', 'language' => 'fre']]));
        $processor = $this->createMock(MkvPropEditProcessor::class);
        $processor->expects(self::never())->method('applyTrackProperties');

        $result = $this->reverter(processor: $processor)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertSame('The file has changed since this edit, so its track properties cannot be written back.', $result->getMessage());
    }

    public function testAFailedReadBeforeTheWriteIsAFailureWithNoWrite(): void
    {
        $this->recorder->method('read')->willReturn(Result::commandFailure('mkvmerge said no'));
        $processor = $this->createMock(MkvPropEditProcessor::class);
        $processor->expects(self::never())->method('applyTrackProperties');

        self::assertTrue($this->reverter(processor: $processor)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70))->isFailure());
    }

    public function testADryRunWritesNothing(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(self::afterEdit()));
        $processor = $this->createMock(MkvPropEditProcessor::class);
        $processor->expects(self::never())->method('applyTrackProperties');
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);

        self::assertTrue($this->reverter(processor: $processor, options: $options)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70))->isDryRunNoOp());
    }

    /**
     * The processor is a singleton a long-lived worker hands to the next task, so Restore
     * writes with all three settings off and then puts back what the earlier task set.
     */
    public function testEachChangedPropertyIsWrittenBackAndTheProcessorSettingsArePutBack(): void
    {
        $this->recorder->method('read')->willReturnOnConsecutiveCalls(Result::successWithArray(self::afterEdit()), Result::successWithArray(self::beforeEdit()));
        $calls = [];
        $processor = $this->recordingProcessor($calls, Result::success());
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(9)));

        $result = $this->reverter(processor: $processor, lifecycle: $this->replacing())->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'dry run off', 'ignore errors off', 'finalize off',
            'delete title 1', 'language 1 eng', 'apply',
            'dry run on', 'ignore errors on', 'finalize on',
        ], $calls);
    }

    /**
     * mkvpropedit gave every track a UID when it edited a file whose tracks had none, so the file
     * is read with its tracks keyed as the record names them, by position, both before the write
     * and after it.
     */
    public function testARecordThatNamesTracksByPositionReadsTheFileByPosition(): void
    {
        $record = new TrackPropertyRevert(100, 200, [['uid' => '#2', 'changes' => ['default' => ['before' => true, 'after' => false]]]]);
        $reads = 0;
        $this->recorder->method('read')->willReturnCallback(static function (string $path, array $keyedAs = []) use (&$reads): Result {
            $default = $reads++ > 0;
            $key = array_key_exists('#2', $keyedAs) ? '#2' : '9002';

            return Result::successWithArray([$key => ['default' => $default]]);
        });
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(9)));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::success());

        $result = $this->reverter(processor: $processor, lifecycle: $this->replacing())->revert(TrackRevertCheck::ready($record, self::file(8), 70));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $reads);
    }

    /** A write that fails still leaves the processor as the earlier task set it. */
    public function testAFailedWriteStillPutsTheProcessorSettingsBack(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(self::afterEdit()));
        $calls = [];
        $processor = $this->recordingProcessor($calls, Result::commandFailure('mkvpropedit said no'));

        $result = $this->reverter(processor: $processor)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertSame(['dry run on', 'ignore errors on', 'finalize on'], array_slice($calls, -3));
    }

    /**
     * A processor whose earlier task left dry run, ignore errors and finalize on, which records
     * each setting and write in $calls and answers the write with $applied.
     *
     * @param list<string> $calls
     * @param Result<mixed> $applied
     */
    private function recordingProcessor(array &$calls, Result $applied): MkvPropEditProcessor&\PHPUnit\Framework\MockObject\Stub
    {
        $processor = $this->createStub(MkvPropEditProcessor::class);
        $processor->method('isDryRun')->willReturn(true);
        $processor->method('isIgnoreErrors')->willReturn(true);
        $processor->method('isFinalize')->willReturn(true);
        $processor->method('deleteTrackTitle')->willReturnCallback(static function (string $uid) use (&$calls, $processor): MkvPropEditProcessor {
            $calls[] = 'delete title ' . $uid;
            return $processor;
        });
        $processor->method('setTrackLanguage')->willReturnCallback(static function (string $uid, string $language) use (&$calls, $processor): MkvPropEditProcessor {
            $calls[] = 'language ' . $uid . ' ' . $language;
            return $processor;
        });
        $processor->method('setIsDryRun')->willReturnCallback(static function (bool $on) use (&$calls): void {
            $calls[] = 'dry run ' . ($on ? 'on' : 'off');
        });
        $processor->method('setIsIgnoreErrors')->willReturnCallback(static function (bool $on) use (&$calls): void {
            $calls[] = 'ignore errors ' . ($on ? 'on' : 'off');
        });
        $processor->method('setFinalize')->willReturnCallback(static function (bool $on) use (&$calls): void {
            $calls[] = 'finalize ' . ($on ? 'on' : 'off');
        });
        $processor->method('applyTrackProperties')->willReturnCallback(static function () use (&$calls, $applied): Result {
            $calls[] = 'apply';
            return $applied;
        });

        return $processor;
    }

    public function testTheSegmentTitleIsWrittenBackThroughTheContainerAndAnAbsentOneDeleted(): void
    {
        $record = new TrackPropertyRevert(100, 200, [
            ['uid' => 'segment', 'changes' => ['title' => ['before' => 'Film-RSG', 'after' => 'Film']]],
            ['uid' => '1', 'changes' => ['title' => ['before' => 'Stereo-RSG', 'after' => 'Stereo']]],
        ]);
        $this->recorder->method('read')->willReturnOnConsecutiveCalls(
            Result::successWithArray(['segment' => ['title' => 'Film'], '1' => ['title' => 'Stereo']]),
            Result::successWithArray(['segment' => ['title' => 'Film-RSG'], '1' => ['title' => 'Stereo-RSG']]),
        );
        $calls = [];
        $processor = $this->createStub(MkvPropEditProcessor::class);
        $processor->method('setContainerTitle')->willReturnCallback(static function (string $title) use (&$calls, $processor): MkvPropEditProcessor {
            $calls[] = 'container ' . $title;
            return $processor;
        });
        $processor->method('setTrackTitle')->willReturnCallback(static function (string $uid, string $title) use (&$calls, $processor): MkvPropEditProcessor {
            $calls[] = 'track ' . $uid . ' ' . $title;
            return $processor;
        });
        $processor->method('applyTrackProperties')->willReturn(Result::success());
        $this->files->method('findFileById')->willReturn(FileLookup::found(self::file(9)));

        $result = $this->reverter(processor: $processor, lifecycle: $this->replacing())->revert(TrackRevertCheck::ready($record, self::file(8), 70));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['container Film-RSG', 'track 1 Stereo-RSG'], $calls);
    }

    public function testAFailedWriteLeavesTheRowsAlone(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(self::afterEdit()));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::commandFailure('mkvpropedit said no'));
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('replaceProcessedFile');

        $result = $this->reverter(processor: $processor, lifecycle: $lifecycle)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvpropedit said no', $result->getMessage());
    }

    /** A hard-linked file comes back as a no-op from the guard, and nothing was written. */
    public function testAHardLinkDeferralIsAFailureWithItsReason(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(self::afterEdit()));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::noOp('The file is hard linked.'));

        $result = $this->reverter(processor: $processor)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('hard linked', $result->getMessage());
    }

    public function testAFileThatDoesNotReadBackIsAFailureAndTheRowsStayAlone(): void
    {
        $this->recorder->method('read')->willReturn(Result::successWithArray(self::afterEdit()));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::success());
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('replaceProcessedFile');

        $result = $this->reverter(processor: $processor, lifecycle: $lifecycle)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not read back', $result->getMessage());
    }

    /** The edit's row keeps the release facts the new row could not take. */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testASuccessMakesANewRowCarriesItsDataSpendsTheRecordAndFinishes(bool $carried): void
    {
        $this->recorder->method('read')->willReturnOnConsecutiveCalls(Result::successWithArray(self::afterEdit()), Result::successWithArray(self::beforeEdit()));
        $restored = self::file(9);
        $this->files->method('findFileById')->willReturn(FileLookup::found($restored));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::success());

        $reverts = $this->createMock(TrackRevertRepository::class);
        $reverts->expects(self::once())->method('delete')->with(70)->willReturn(Result::success());
        $this->reverts = $reverts;
        $satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $satellites->expects(self::once())->method('carryOverFile')->with(8, 9, self::anything())->willReturn(Result::success());
        $releases = $this->createMock(MediaFileReleaseRepository::class);
        $releases->expects(self::once())->method('carryOverAndMerge')->with(8, 9, 'a.mkv', 'a.mkv', self::anything())
            ->willReturn($carried ? Result::successWithInt(1) : Result::databaseFailure('carry refused'));
        $restore = $this->createMock(FileRestoreService::class);
        $restore->expects(self::once())->method('finishRestore')->with($restored, 8, [], $carried);

        $result = $this->reverter(processor: $processor, lifecycle: $this->replacing(), satellites: $satellites, releases: $releases, restore: $restore)
            ->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'restored_media_file_id'   => 9,
            'restored_path'            => self::PATH,
            'superseded_media_file_id' => 8,
            'source_path'              => self::PATH,
        ], $result->getValue());
    }

    public function testARowThatCannotBeWrittenIsAFailureAndTheRecordStays(): void
    {
        $this->recorder->method('read')->willReturnOnConsecutiveCalls(Result::successWithArray(self::afterEdit()), Result::successWithArray(self::beforeEdit()));
        $processor = self::createStub(MkvPropEditProcessor::class);
        $processor->method('applyTrackProperties')->willReturn(Result::success());
        $lifecycle = self::createStub(MediaFileLifecycleRepository::class);
        $lifecycle->method('replaceProcessedFile')->willReturn(null);
        $reverts = $this->createMock(TrackRevertRepository::class);
        $reverts->expects(self::never())->method('delete');
        $this->reverts = $reverts;

        $result = $this->reverter(processor: $processor, lifecycle: $lifecycle)->revert(TrackRevertCheck::ready(self::record(), self::file(8), 70));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be updated', $result->getMessage());
    }

    private function replacing(): MediaFileLifecycleRepository
    {
        $lifecycle = $this->createMock(MediaFileLifecycleRepository::class);
        $lifecycle->expects(self::once())->method('replaceProcessedFile')
            ->with(self::PATH, self::PATH, DeleteReason::ROLLED_BACK, self::anything(), null, 8, null)
            ->willReturn(['ok' => true, 'old_media_file_id' => 8, 'new_media_file_id' => 9, 'media_item_id' => 42, 'file_path' => self::PATH]);

        return $lifecycle;
    }

    private static function record(): TrackPropertyRevert
    {
        return new TrackPropertyRevert(100, 200, [['uid' => '1', 'changes' => [
            'title'    => ['before' => null, 'after' => 'New'],
            'language' => ['before' => 'eng', 'after' => 'fre'],
        ]]]);
    }

    /** @return array<array-key, array<string, bool|string|null>> */
    private static function afterEdit(): array
    {
        return ['1' => ['title' => 'New', 'language' => 'fre']];
    }

    /** @return array<array-key, array<string, bool|string|null>> */
    private static function beforeEdit(): array
    {
        return ['1' => ['title' => null, 'language' => 'eng']];
    }

    private static function file(int $id, ?string $deletedAt = null): MediaFile
    {
        return MediaFile::fromRow(['id' => $id, 'media_item_id' => 42, 'file_path' => self::PATH, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'deleted_at' => $deletedAt, 'created_at' => '2026-11-01 00:00:00']);
    }

    private function reverter(
        ?MkvPropEditProcessor $processor = null,
        ?MediaFileLifecycleRepository $lifecycle = null,
        ?MediaManagerSatelliteRepository $satellites = null,
        ?MediaFileReleaseRepository $releases = null,
        ?FileRestoreService $restore = null,
        ?RunOptions $options = null,
        ?LoggerInterface $logger = null,
    ): TrackPropertyReverter {
        if ($satellites === null) {
            $satellites = self::createStub(MediaManagerSatelliteRepository::class);
            $satellites->method('carryOverFile')->willReturn(Result::success());
        }
        if ($releases === null) {
            $releases = self::createStub(MediaFileReleaseRepository::class);
            $releases->method('carryOverAndMerge')->willReturn(Result::success());
        }

        return new TrackPropertyReverter(
            $this->reverts,
            $this->files,
            $lifecycle ?? self::createStub(MediaFileLifecycleRepository::class),
            $satellites,
            $releases,
            $restore ?? self::createStub(FileRestoreService::class),
            $processor ?? self::createStub(MkvPropEditProcessor::class),
            $this->recorder,
            self::createStub(EdgeHashReader::class),
            $this->writePolicy,
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            $options ?? self::createStub(RunOptions::class),
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
        );
    }
}
