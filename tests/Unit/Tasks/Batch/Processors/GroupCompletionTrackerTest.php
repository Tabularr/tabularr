<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * GroupCompletionTracker counts per-group completion and fires the title-level
 * Servarr rescan the moment a group's last file is marked done. But only when at
 * least one file in that group asked for a rescan (needsUpdate). The single
 * observable side effect is ServarrProcessor::rescan(), so every assertion here is
 * on whether. And how many times, and with which titlePath. That fires.
 *
 * A completion-fire false negative silently skips a Servarr rescan (stale library);
 * a false positive rescans a half-finished title. Both directions are pinned.
 */
final class GroupCompletionTrackerTest extends TestCase
{
    /**
 * A TitlePathResolver that treats the parent-of-parent as the title and the
 * parent folder name as the season. Matching the '/Title/Season/file' fixtures
 * used here.
 */
    private function resolver(): TitlePathResolver
    {
        $resolver = self::createStub(TitlePathResolver::class);
        $resolver->method('getTitlePath')->willReturnCallback(
            static fn(string $path): string => dirname(dirname($path)),
        );
        $resolver->method('extractSeasonFolder')->willReturnCallback(
            static fn(string $path): string => basename(dirname($path)),
        );
        return $resolver;
    }

    private function item(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    /**
 * A run that asks connections to rescan unless a test says otherwise.
 *
 * The switch is a master option, so it is set on {@see RunOptions} rather
 * than passed as a task-option map. Most tests here are about the completion
 * accounting and only want the broadcast to be observable at all, hence the
 * on-by-default helper. {@see testPushRequestsDefaultOnWhileTheConnectionFiltersThem()}
 * builds the bare run instead, and that is the one that pins the shipped default.
 */
    private function tracker(
        LibraryChangeBroadcaster $broadcaster,
        bool $ask = true,
        bool $renameInMediaManager = false,
        ?MediaManagerRenameLauncher $launcher = null,
        bool $dryRun = false,
    ): GroupCompletionTracker {
        $runOptions = new RunOptions([]);
        $runOptions->setScriptDefaults([
            'ask_connections_to_rescan' => $ask,
            'rename_in_media_manager' => $renameInMediaManager,
            'dry_run'                 => $dryRun,
        ]);
        return new GroupCompletionTracker(
            $this->resolver(),
            $broadcaster,
            $runOptions,
            $launcher ?? self::createStub(MediaManagerRenameLauncher::class),
            new ResultHandler(new SpyLogger()),
            self::createStub(\App\Tasks\System\HeldFolderScans::class),
        );
    }

    /** A run that does not state the switch. The engine baseline, exactly as shipped. */
    private function bareRunTracker(LibraryChangeBroadcaster $broadcaster): GroupCompletionTracker
    {
        return new GroupCompletionTracker(
            $this->resolver(),
            $broadcaster,
            new RunOptions([]),
            self::createStub(MediaManagerRenameLauncher::class),
            new ResultHandler(new SpyLogger()),
            self::createStub(\App\Tasks\System\HeldFolderScans::class),
        );
    }

    // -------------------------------------------------------------------------
    // The group index itself

    // Every test below this block observes the tracker through the ONE side
    // effect it has - the title rescan - which reaches only the 'title' groups.
    // The single/season/directory/all bookkeeping is stamped onto the TaskRunFile
    // and read back by the progress dispatcher, and nothing asserted it: 55 of
    // this file's mutants sat in those four blocks, including every group's
    // counters and each of the five fan-out calls that mark a file done.
    // -------------------------------------------------------------------------

    /**
 * Every group kind gets an id, and the ids are distinct per group. A file
 * with no group id for a kind is a file that kind's progress never counts.
 */
    public function testEveryGroupKindIsStampedOntoTheItem(): void
    {
        $tracker = $this->tracker(self::createStub(LibraryChangeBroadcaster::class));
        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S02/e01.mkv', '/lib/ShowB/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        $items = [];
        foreach ($files as $path) {
            $item = $this->item($path);
            $tracker->stampGroupIds($item, $path);
            $items[] = $item;
        }

        foreach ($items as $index => $item) {
            self::assertNotNull($item->getSingleGroupId(), "file {$index} has no single group");
            self::assertNotNull($item->getTitleGroupId(), "file {$index} has no title group");
            self::assertNotNull($item->getSeasonGroupId(), "file {$index} has no season group");
            self::assertNotNull($item->getDirectoryGroupId(), "file {$index} has no directory group");
            self::assertNotNull($item->getAllGroupId(), "file {$index} has no all group");
        }

        // One title group for ShowA (two seasons), one for ShowB.
        self::assertSame($items[0]->getTitleGroupId(), $items[1]->getTitleGroupId());
        self::assertNotSame($items[0]->getTitleGroupId(), $items[2]->getTitleGroupId());

        // Seasons and directories are per-folder, so all three differ.
        self::assertCount(3, array_unique(array_map(static fn(TaskRunFile $i): ?int => $i->getSeasonGroupId(), $items)));
        self::assertCount(3, array_unique(array_map(static fn(TaskRunFile $i): ?int => $i->getDirectoryGroupId(), $items)));

        // ...and every file in the run is in the one ALL group.
        self::assertCount(1, array_unique(array_map(static fn(TaskRunFile $i): ?int => $i->getAllGroupId(), $items)));

        // SINGLE is unique per file and allocated in order.
        $singles = array_map(static fn(TaskRunFile $i): ?int => $i->getSingleGroupId(), $items);
        self::assertCount(3, array_unique($singles));
        self::assertSame($singles, [$singles[0], $singles[0] + 1, $singles[0] + 2], 'single ids count up, one per file');
    }

    /**
 * The season key is `titlePath . "//" . season`. Without the separator a
 * title whose path ends where another title's season begins collides, and
 * two unrelated folders share one season group - so one of them never
 * completes and the other completes early.
 */
    public function testTheSeasonKeySeparatesTheTitleFromTheSeason(): void
    {
        $tracker = $this->tracker(self::createStub(LibraryChangeBroadcaster::class));
        // '/lib/A' + 'BS01' vs '/lib/AB' + 'S01' - the same string once the
        // separator is gone.
        $files = ['/lib/A/BS01/e01.mkv', '/lib/AB/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        $first = $this->item($files[0]);
        $second = $this->item($files[1]);
        $tracker->stampGroupIds($first, $files[0]);
        $tracker->stampGroupIds($second, $files[1]);

        self::assertNotSame(
            $first->getSeasonGroupId(),
            $second->getSeasonGroupId(),
            'two different title/season pairs must not share a season group',
        );
    }

    /**
 * Marking a file done decrements EVERY group it belongs to. Each of the five
 * calls is separately deletable, and dropping one leaves that kind's group
 * open forever - a progress bar that never reaches the end.
 */
    public function testMarkingAFileDoneAdvancesEveryGroupKind(): void
    {
        $tracker = $this->recordingTracker();

        $files = ['/lib/ShowA/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);
        $item = $this->item($files[0]);
        $tracker->stampGroupIds($item, $files[0]);

        $tracker->markGroupFileDone($item, false, []);

        $completed = $tracker->completed;
        sort($completed);
        self::assertSame(['all', 'directory', 'season', 'single', 'title'], $completed);
    }

    /**
 * The by-path fallback - used when an exception prevented TaskRunFile creation
 * - advances the four groups it can derive from the path, and deliberately
 * not SINGLE (never pre-allocated) or LIBRARY (no DB identity).
 */
    public function testTheByPathFallbackAdvancesTheFourPathDerivedGroups(): void
    {
        $tracker = $this->recordingTracker();

        $files = ['/lib/ShowA/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        $tracker->markGroupFileDoneByPath($files[0]);

        $completed = $tracker->completed;
        sort($completed);
        self::assertSame(['all', 'directory', 'season', 'title'], $completed);
    }

    /**
 * The library group is accumulated per item and flushed at end-of-run, and
 * only for items that actually carry a library id.
 */
    public function testTheLibraryGroupIsFlushedOnlyForItemsThatCarryALibraryId(): void
    {
        $tracker = $this->recordingTracker();
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv']);

        $withLibrary = $this->item('/lib/ShowA/S01/e01.mkv');
        // library_id arrives through the DB identity resolver, not a setter.
        $withLibrary->setDbIdentityResolver(static fn(): array => ['library_id' => 4]);
        $tracker->stampGroupIds($withLibrary, '/lib/ShowA/S01/e01.mkv');
        $withoutLibrary = $this->item('/lib/ShowA/S01/e02.mkv');
        $tracker->stampGroupIds($withoutLibrary, '/lib/ShowA/S01/e02.mkv');

        $tracker->markGroupFileDone($withLibrary, true, []);
        $tracker->markGroupFileDone($withoutLibrary, false, []);
        self::assertSame([], $tracker->libraryCompletions, 'nothing fires before the flush');

        $tracker->flushLibraryGroupCompletions();
        self::assertSame([4], $tracker->libraryCompletions, 'the one library that had a file fires once at end-of-run');

        $tracker->flushLibraryGroupCompletions();
        self::assertSame([4], $tracker->libraryCompletions, 'and the accumulator is cleared, so a second flush is silent');
    }

    /**
 * A group fires its completion exactly once, however many times a file in it
 * is marked done afterwards - the counters are freed the moment the group
 * closes.
 */
    public function testAGroupCompletesExactlyOnce(): void
    {
        $tracker = $this->recordingTracker();
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, false, []);
        $tracker->markGroupFileDone($item, false, []);

        self::assertSame(1, count(array_filter($tracker->completed, static fn(string $t): bool => $t === 'title')));
    }

    /** Both engine baselines reach the broadcaster for connection filtering. */
    public function testPushRequestsDefaultOnWhileTheConnectionFiltersThem(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowA'], true, true);

        $tracker = $this->bareRunTracker($broadcaster); // no options at all
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, true, []);
    }

    /**
     * A title whose folder the run moved, as Shorten the Title Folder has Sonarr or Radarr move
     * one, is rescanned at the folder it has now, because the media manager holds it there and
     * sends nothing for the folder it left.
     */
    public function testATitleTheRunMovedIsRescannedAtItsNewFolder(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')
            ->with(['/lib/Show...'], true, true, ['/lib/Show.../S01/e01....mkv']);

        $tracker = $this->tracker($broadcaster);
        $tracker->followMovedFolders(static fn(string $path): ?string => str_starts_with($path, '/lib/ShowA') ? '/lib/Show...' . substr($path, strlen('/lib/ShowA')) : null);
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, true, [new \App\Tasks\Batch\Results\OutputFile('/lib/Show.../S01/e01....mkv', \App\Tasks\Batch\Results\OutputKind::Move)]);
    }

    /** Explicit run choices reach both broadcaster arguments. */
    public function testBothSwitchesReachTheBroadcasterWhenTheRunTurnsThemOn(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowA'], true, true);

        $tracker = $this->tracker($broadcaster);
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, true, []);
    }

    /** Split outputs join the app read scope while unchanged inputs in the same title stay outside it. */
    public function testTaskOutputsAndOnlyChangedInputsReachTheAppReadScope(): void
    {
        $files = ['/lib/ShowA/S01/combined.mkv', '/lib/ShowA/S01/unchanged.mkv'];
        $outputs = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv'];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')
            ->with(['/lib/ShowA'], true, true, $outputs);
        $tracker = $this->tracker($broadcaster);
        $tracker->buildGroupIndex($files);
        $changed = $this->item($files[0]);
        $unchanged = $this->item($files[1]);
        $tracker->stampGroupIds($changed, $files[0]);
        $tracker->stampGroupIds($unchanged, $files[1]);

        $tracker->markGroupFileDone($changed, true, array_map(
            static fn(string $path): OutputFile => new OutputFile($path, OutputKind::AddIndependent),
            $outputs,
        ));
        $tracker->markGroupFileDone($unchanged, false, []);
    }

    /**
 * A tracker that records which group kinds completed, so the fan-out can be
 * observed without a side effect for every kind (only 'title' has one).
 */
    private function recordingTracker(): RecordingGroupCompletionTracker
    {
        return new RecordingGroupCompletionTracker(
            $this->resolver(),
            self::createStub(LibraryChangeBroadcaster::class),
            new RunOptions([]),
            self::createStub(MediaManagerRenameLauncher::class),
            new ResultHandler(new SpyLogger()),
            self::createStub(\App\Tasks\System\HeldFolderScans::class),
        );
    }

    /**
     * Rename in media managers queues one rename run per title with the files that changed.
     * That run rescans first and tells the media servers after the rename, so this run sends
     * neither, and Sonarr does not rescan the title twice.
     */
    public function testARenameIsQueuedWithTheChangedFilesAndTheRescansWait(): void
    {
        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv'];
        $launcher = $this->createMock(MediaManagerRenameLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with('/lib/ShowA', ['/lib/ShowA/S01/e01.mkv'])
            ->willReturn(Result::successWithArray(['job_id' => 5]));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowA'], false, false);

        $tracker = $this->tracker($broadcaster, true, true, $launcher);
        $tracker->buildGroupIndex($files);
        $changed = $this->item($files[0]);
        $unchanged = $this->item($files[1]);
        $tracker->stampGroupIds($changed, $files[0]);
        $tracker->stampGroupIds($unchanged, $files[1]);

        $tracker->markGroupFileDone($changed, true, []);
        $tracker->markGroupFileDone($unchanged, false, []);
    }

    /** The rename takes the processed video while the media-server reads take the file the task wrote. */
    public function testARenameTakesTheProcessedFileWhileTheReadsTakeItsOutputs(): void
    {
        $video = '/lib/ShowA/S01/e01.mkv';
        $subtitle = '/lib/ShowA/S01/e01.en.srt';
        $launcher = $this->createMock(MediaManagerRenameLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->with('/lib/ShowA', [$video])
            ->willReturn(Result::successWithArray(['job_id' => 5]));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')
            ->with(['/lib/ShowA'], false, false, [$subtitle]);

        $tracker = $this->tracker($broadcaster, true, true, $launcher);
        $tracker->buildGroupIndex([$video]);
        $item = $this->item($video);
        $tracker->stampGroupIds($item, $video);

        $tracker->markGroupFileDone($item, true, [new OutputFile($subtitle, OutputKind::Add)]);
    }

    /** A title no Sonarr or Radarr owns queues nothing, so both rescans are sent at once. */
    public function testATitleWithNothingToRenameKeepsItsRescans(): void
    {
        $launcher = $this->createMock(MediaManagerRenameLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::noOp('No Sonarr or Radarr owns it.'));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowA'], true, true);

        $tracker = $this->tracker($broadcaster, true, true, $launcher);
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, true, []);
    }

    /** @return iterable<string, array{bool, bool, bool}> update, rename, dry run */
    public static function runsThatQueueNoRename(): iterable
    {
        yield 'rename off' => [true, false, false];
        yield 'rescan off' => [false, true, false];
        yield 'dry run' => [true, true, true];
    }

    #[DataProvider('runsThatQueueNoRename')]
    public function testARenameNeedsTheRescanTheRenameAndARealRun(bool $update, bool $rename, bool $dryRun): void
    {
        $launcher = $this->createMock(MediaManagerRenameLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $tracker = $this->tracker(self::createStub(LibraryChangeBroadcaster::class), $update, $rename, $launcher, $dryRun);
        $tracker->buildGroupIndex(['/lib/ShowA/S01/e01.mkv']);
        $item = $this->item('/lib/ShowA/S01/e01.mkv');
        $tracker->stampGroupIds($item, '/lib/ShowA/S01/e01.mkv');

        $tracker->markGroupFileDone($item, true, []);
    }

    public function testTitleRescanFiresOnceWhenTheLastNeedsRescanFileIsDone(): void
    {
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowA'], true, true);

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $b = $this->item($files[1]);
        $tracker->stampGroupIds($a, $files[0]);
        $tracker->stampGroupIds($b, $files[1]);

        // First file done (needs a rescan). Group is not yet complete, so nothing fires.
        $tracker->markGroupFileDone($a, true, []);
        // Last file done. Group reaches its total and the title rescan fires exactly once.
        $tracker->markGroupFileDone($b, false, []);
    }

    /**
     * A run stopped between two seasons of a series asks about the series at its end with the files of the
     * first season it changed, as the series' completion would have, and asks about nothing for a title it
     * changed nothing in. The first changed file of each title writes the title down once for a run that is
     * ended with its process before its end, see MediaServerNotifier::changingInPlace().
     */
    public function testARunStoppedBetweenTwoSeasonsAsksAboutTheSeriesItChangedAtItsEnd(): void
    {
        $asked = [];
        $written = [];
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('afterInPlaceChange')->willReturnCallback(static function (array $paths, bool $managers, bool $servers, array $files) use (&$asked): void {
            $asked[] = [$paths, $managers, $servers, $files];
        });
        $broadcaster->method('changingInPlace')->willReturnCallback(static function (string $path) use (&$written): void {
            $written[] = $path;
        });
        $tracker = $this->tracker($broadcaster);
        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv', '/lib/ShowA/S02/e01.mkv', '/lib/ShowA/S02/e02.mkv', '/lib/ShowB/S01/e01.mkv', '/lib/ShowB/S01/e02.mkv'];
        $tracker->buildGroupIndex($files);
        $items = [];
        foreach ($files as $file) {
            $items[$file] = $this->item($file);
            $tracker->stampGroupIds($items[$file], $file);
        }
        // The first season of ShowA is changed, the run stops in its second, and ShowB is checked and left as it was.
        $tracker->markGroupFileDone($items[$files[0]], true, []);
        $tracker->markGroupFileDone($items[$files[1]], true, []);
        $tracker->markGroupFileDone($items[$files[4]], false, []);
        self::assertSame([], $asked, 'nothing is asked before the run ends');
        self::assertSame(['/lib/ShowA/S01/e01.mkv'], $written, 'the series is written down once, with its first changed file');

        $tracker->askAboutUnfinishedTitles();
        $tracker->askAboutUnfinishedTitles();

        self::assertSame([[['/lib/ShowA'], true, true, ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv']]], $asked);
    }

    public function testRescanDoesNotFireBeforeTheGroupIsComplete(): void
    {
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::never())->method('afterInPlaceChange');

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $tracker->stampGroupIds($a, $files[0]);

        // Only one of the two files is done. The title group is still open.
        $tracker->markGroupFileDone($a, true, []);
    }

    public function testNoRescanWhenNoFileInTheGroupAskedForOne(): void
    {
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::never())->method('afterInPlaceChange');

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowA/S01/e02.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $b = $this->item($files[1]);
        $tracker->stampGroupIds($a, $files[0]);
        $tracker->stampGroupIds($b, $files[1]);

        // The group completes, but no file ever set needsRescan. So no rescan.
        $tracker->markGroupFileDone($a, false, []);
        $tracker->markGroupFileDone($b, false, []);
    }

    public function testLibraryGroupsForwardTheRescanFlag(): void
    {
        $tracker = $this->recordingTracker();
        $changed = new TaskRunFile('/changed.mkv');
        $changed->setDbIdentityResolver(static fn(): array => ['library_id' => 7]);
        $unchanged = new TaskRunFile('/unchanged.mkv');
        $unchanged->setDbIdentityResolver(static fn(): array => ['library_id' => 8]);

        $tracker->markGroupFileDone($changed, true, []);
        $tracker->markGroupFileDone($unchanged, false, []);

        $tracker->flushLibraryGroupCompletions();
        $tracker->flushLibraryGroupCompletions();
        self::assertSame([[7, true]], $tracker->libraryRescans);
    }

    public function testASingleFileTitleRescansImmediatelyOnThatFile(): void
    {
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowB'], true, true);

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowB/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $tracker->stampGroupIds($a, $files[0]);

        // total == 1, so the very first done reaches the total and fires immediately.
        $tracker->markGroupFileDone($a, true, []);
    }

    public function testAnUncheckedChoiceAsksNoConnection(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())
            ->method('afterInPlaceChange')
            ->with(['/lib/ShowB'], false, false);

        $tracker = $this->tracker($broadcaster, ask: false);
        $path = '/lib/ShowB/S01/e01.mkv';
        $tracker->buildGroupIndex([$path]);
        $item = $this->item($path);
        $tracker->stampGroupIds($item, $path);
        $tracker->markGroupFileDone($item, true, []);
    }

    public function testEachTitleRescansIndependentlyWithItsOwnPath(): void
    {
        $servarr = self::createStub(LibraryChangeBroadcaster::class);
        $seen = [];
        $servarr->method('afterInPlaceChange')->willReturnCallback(
            static function (array $titlePaths) use (&$seen): void {
                $seen[] = $titlePaths[0];
            },
        );

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowA/S01/e01.mkv', '/lib/ShowB/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $b = $this->item($files[1]);
        $tracker->stampGroupIds($a, $files[0]);
        $tracker->stampGroupIds($b, $files[1]);

        $tracker->markGroupFileDone($a, true, []);
        $tracker->markGroupFileDone($b, true, []);

        self::assertSame(['/lib/ShowA', '/lib/ShowB'], $seen, 'each completed title rescans its own path');
    }

    public function testMarkGroupFileDoneByPathCountsTowardCompletionButNeverAsksForARescanItself(): void
    {
        // The by-path fallback (used when a TaskRunFile could not be created) must still
        // count toward the group total, but it always passes needsRescan=false. So on
        // its own it completes a group WITHOUT triggering a rescan.
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::never())->method('afterInPlaceChange');

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowC/S01/e01.mkv'];
        $tracker->buildGroupIndex($files);

        // No stampGroupIds / TaskRunFile at all. The file vanished before creation.
        $tracker->markGroupFileDoneByPath($files[0]);
    }

    public function testByPathCompletesAGroupThatAnEarlierNeedsRescanFileOpened(): void
    {
        // One real file needed a rescan, the sibling vanished and is closed via the
        // by-path fallback. The group still reaches its total and the rescan fires,
        // because the needs-rescan flag was already latched by the first file.
        $servarr = $this->createMock(LibraryChangeBroadcaster::class);
        $servarr->expects(self::once())->method('afterInPlaceChange')->with(['/lib/ShowD'], true, true);

        $tracker = $this->tracker($servarr);

        $files = ['/lib/ShowD/S01/e01.mkv', '/lib/ShowD/S01/e02.mkv'];
        $tracker->buildGroupIndex($files);

        $a = $this->item($files[0]);
        $tracker->stampGroupIds($a, $files[0]);

        $tracker->markGroupFileDone($a, true, []);       // opens + latches needsRescan
        $tracker->markGroupFileDoneByPath($files[1]); // closes the group
    }
}

/**
 * Records every group completion by kind, so the four kinds with no production
 * callback are still observable.
 */
final class RecordingGroupCompletionTracker extends GroupCompletionTracker
{
    /** @var list<int> */
    public array $libraryCompletions = [];

    /** @var list<array{int, bool}> */
    public array $libraryRescans = [];

    /** @var list<string> the group kinds that completed, in order */
    public array $completed = [];

    #[\Override]
    protected function onGroupComplete(string $type, int $groupId): void
    {
        $this->completed[] = $type;
        parent::onGroupComplete($type, $groupId);
    }

    #[\Override]
    protected function onLibraryGroupComplete(int $libraryId, bool $needsRescan): void
    {
        $this->libraryCompletions[] = $libraryId;
        $this->libraryRescans[] = [$libraryId, $needsRescan];
        parent::onLibraryGroupComplete($libraryId, $needsRescan);
    }
}
