<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Files\PathAnswerChild;
use App\Core\Files\ShareRootCheck;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Cleanup\TrashSurveyAnswer;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * A web request asks about trash roots through children, and never waits longer than its
 * patience, however long a child is held.
 *
 * A test cannot hold a real share, so a held child is a script of the test's own that sleeps
 * where `bin/trash-survey.php` would wait in the kernel.
 */
final class TrashSurveyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The line the real child writes before it touches its root. */
    private const string READY = 'echo json_encode(["survey" => "ready"]), "\n"; flush();';

    /** A child that says its root is silent, as one does for a share whose server timed out. */
    private const string SAYS_SILENT = 'echo json_encode(["survey" => "ready"]), "\n", json_encode(["survey" => "state", "state" => "silent"]), "\n", json_encode(["survey" => "done"]), "\n";';

    /** How many children a test that needs one started within the patience asks for. */
    private const int START_TRIES = 5;

    private string $base;

    protected function setUp(): void
    {
        $this->base = $this->createTemporaryDirectory('trash-survey');
    }

    /**
     * A child holds none of the files this process had open, so a root that stops answering
     * keeps none of them open while its child waits.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testAChildHoldsNoDescriptorThisProcessHadOpen(): void
    {
        // Where bash is is asked once a process, and a test before this one may have asked under a
        // PATH of its own, where no bash is. A shell that is not bash closes descriptors 3 to 9 alone.
        (new \ReflectionProperty(ProcessUtils::class, 'bashPath'))->setValue(null, null);
        $held = $this->base . '/held.mkv';
        file_put_contents($held, 'held');
        $handles = [];
        for ($i = 0; $i < 12; $i++) {
            $handle = fopen($held, 'r');
            self::assertIsResource($handle);
            $handles[] = $handle;
        }
        $child = $this->child('$inherited = false;'
            . ' foreach (glob("/proc/self/fd/*") ?: [] as $fd) { $inherited = $inherited || @readlink($fd) === ' . var_export(realpath($held), true) . '; }'
            . ' echo json_encode(["survey" => "state", "state" => $inherited ? "gone" : "present"]), "\n", json_encode(["survey" => "done"]), "\n";');

        $answer = $this->survey($child)->ask(['root' => ['root' => $this->base, 'volume' => null, 'paths' => []]])['root'];
        foreach ($handles as $handle) {
            fclose($handle);
        }

        self::assertSame(TrashRootJudgment::PRESENT, $answer->state);
    }

    /** The real child answers present, gone and offline, and which copies under a present root are files. */
    public function testTheChildAnswersEachRootAndEachCopy(): void
    {
        mkdir($this->base . '/here/.trash', 0777, true);
        file_put_contents($this->base . '/here/.trash/a.mkv', 'x');
        mkdir($this->base . '/removed');
        file_put_contents($this->base . '/removed/kept.txt', 'x');
        mkdir($this->base . '/mount-point');
        file_put_contents($this->base . '/mount-point/left-behind.txt', 'x');
        $volume = (new VolumeIdentity())->of($this->base . '/removed');
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }
        $startedAt = hrtime(true);

        $answers = $this->survey(patience: 20.0)->ask([
            'here' => ['root' => $this->base . '/here/.trash', 'volume' => null, 'paths' => [
                'file:1' => $this->base . '/here/.trash/a.mkv',
                'file:2' => $this->base . '/here/.trash/b.mkv',
            ]],
            'removed' => ['root' => $this->base . '/removed/.trash', 'volume' => $volume, 'paths' => ['file:3' => $this->base . '/removed/.trash/c.mkv']],
            'unmounted' => ['root' => $this->base . '/mount-point/.trash', 'volume' => 'cifs://nas/media', 'paths' => []],
        ]);

        self::assertSame(TrashRootJudgment::PRESENT, $answers['here']->state);
        self::assertSame(['file:1' => true, 'file:2' => false], $answers['here']->present);
        self::assertSame(TrashRootJudgment::GONE, $answers['removed']->state);
        self::assertSame([], $answers['removed']->present, 'A root that is not there checks no copy.');
        self::assertSame(TrashRootJudgment::OFFLINE, $answers['unmounted']->state);
        self::assertLessThan(20.0, (hrtime(true) - $startedAt) / 1e9);
        self::assertFalse($answers['here']->volumeRecorded);
        self::assertTrue($answers['here']->copyUnreachable('file:2'), 'A missing copy with no recorded volume is not read as missing.');
        self::assertFalse($answers['here']->copyUnreachable('file:1'));
    }

    /**
     * The real child deletes what it is asked to under a present root, prunes the folders the
     * last copy leaves, and says what happened to each copy. A folder at a copy's path stays.
     */
    public function testTheChildDeletesEachCopyAndSaysWhatHappened(): void
    {
        $root = $this->base . '/delete/.trash';
        mkdir($root . '/Task/Show', 0777, true);
        mkdir($root . '/Task/folder.mkv', 0777, true);
        file_put_contents($root . '/Task/Show/a.mkv', 'x');
        file_put_contents($root . '/Task/kept.mkv', 'x');

        $answer = $this->survey(patience: 20.0)->delete(['root' => ['root' => $root, 'volume' => null, 'paths' => [
            'file:1' => $root . '/Task/Show/a.mkv',
            'file:2' => $root . '/Task/missing.mkv',
            'file:3' => $root . '/Task/folder.mkv',
        ]]])['root'];

        self::assertSame(TrashRootJudgment::PRESENT, $answer->state);
        self::assertSame(
            ['file:1' => TrashSurveyAnswer::DELETED, 'file:2' => TrashSurveyAnswer::MISSING, 'file:3' => TrashSurveyAnswer::REFUSED],
            $answer->outcomes,
        );
        self::assertDirectoryDoesNotExist($root . '/Task/Show', 'The folder the last copy left is pruned.');
        self::assertFileExists($root . '/Task/kept.mkv');
        self::assertDirectoryExists($root . '/Task/folder.mkv');
    }

    /**
     * A copy found missing once its root has stopped answering part way through the delete has
     * no outcome, so it keeps its record, while one missing under a root that still answers is
     * missing. A share that unmounts fails every later copy at once.
     */
    public function testACopyMissingAfterItsRootStoppedAnsweringHasNoOutcome(): void
    {
        $root = $this->base . '/unmounting/.trash';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.mkv', 'x');
        $question = (string) json_encode(['root' => $root, 'volume' => null, 'paths' => ['file:1' => $root . '/a.mkv', 'file:2' => $root . '/b.mkv', 'file:3' => $root . '/c.mkv'], 'delete' => true]);

        [, $gone] = $this->answer($question, static fn(): bool => false);
        file_put_contents($root . '/a.mkv', 'x');
        [, $there] = $this->answer($question, static fn(): bool => true);

        self::assertSame(['file:1' => TrashSurveyAnswer::DELETED], self::outcomes($gone));
        self::assertSame(['file:1' => TrashSurveyAnswer::DELETED, 'file:2' => TrashSurveyAnswer::MISSING, 'file:3' => TrashSurveyAnswer::MISSING], self::outcomes($there));
    }

    /**
     * The outcome each `deleted` line gives, by key.
     *
     * @param list<array<mixed>> $lines
     * @return array<string, mixed>
     */
    private static function outcomes(array $lines): array
    {
        $outcomes = [];
        foreach ($lines as $line) {
            if (($line['survey'] ?? null) === 'deleted' && is_string($line['key'] ?? null)) {
                $outcomes[$line['key']] = $line['outcome'] ?? null;
            }
        }

        return $outcomes;
    }

    /**
     * Under a root on another volume than the recorded one, the child deletes a copy found at its
     * path, and gives a missing one no outcome, because it may be on the volume that went away.
     */
    public function testTheChildDeletesOnlyTheCopiesFoundUnderARootOnAnotherVolume(): void
    {
        $root = $this->base . '/other/.trash';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.mkv', 'x');

        $answer = $this->survey(patience: 20.0)->delete(['root' => ['root' => $root, 'volume' => 'cifs://nas/media', 'paths' => [
            'file:1' => $root . '/a.mkv',
            'file:2' => $root . '/b.mkv',
        ]]])['root'];

        self::assertSame(TrashRootJudgment::ELSEWHERE, $answer->state);
        self::assertSame(['file:1' => TrashSurveyAnswer::DELETED], $answer->outcomes);
        self::assertFileDoesNotExist($root . '/a.mkv');
    }

    /**
     * Under a root on another volume, the child checks every copy whether or not it was asked to
     * check copies under a present root. A present root with `check` off checks none.
     */
    public function testTheChildChecksEachCopyUnderARootOnAnotherVolume(): void
    {
        $root = $this->base . '/checked/.trash';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.mkv', 'x');
        $paths = ['file:1' => $root . '/a.mkv', 'file:2' => $root . '/b.mkv'];
        $volume = (new VolumeIdentity())->of($root);

        $answers = $this->survey(patience: 20.0)->ask([
            'elsewhere' => ['root' => $root, 'volume' => 'cifs://nas/media', 'paths' => $paths, 'check' => false],
            'present' => ['root' => $root, 'volume' => $volume, 'paths' => $paths, 'check' => false],
        ]);

        self::assertSame(TrashRootJudgment::ELSEWHERE, $answers['elsewhere']->state);
        self::assertSame(['file:1' => true, 'file:2' => false], $answers['elsewhere']->present);
        self::assertFalse($answers['elsewhere']->copyUnreachable('file:1'));
        self::assertTrue($answers['elsewhere']->copyUnreachable('file:2'));
        self::assertSame(TrashRootJudgment::PRESENT, $answers['present']->state);
        self::assertSame([], $answers['present']->present);
    }

    /**
     * A delete child that stops answering is ended once a copy takes longer than the stall, and
     * the copies it had not reached have no outcome. The worker waits the stall, not the share.
     *
     * The child has 20 s to start, because a PHP start under load passed the old 0.5 s here on
     * 2026-11-12. A worker that waited out the held child would take 30 s after the start.
     */
    public function testADeleteChildThatStallsIsEndedAfterTheStall(): void
    {
        $child = $this->child(
            self::READY
            . 'echo json_encode(["survey" => "state", "state" => "present"]), "\n";'
            . 'echo json_encode(["survey" => "deleted", "key" => "file:1", "outcome" => "deleted"]), "\n";'
            . 'flush(); usleep(30_000_000);',
        );
        $survey = new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), ProbeGuardFactory::probesEverything(), $child, '--', 1.0, 1.0, 20.0);
        $startedAt = hrtime(true);

        $answer = $survey->delete(['root' => ['root' => $this->base, 'volume' => 'serial:1', 'paths' => ['file:1' => 'a', 'file:2' => 'b']]])['root'];

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertSame(TrashSurveyAnswer::DELETED, $answer->outcome('file:1'));
        self::assertNull($answer->outcome('file:2'));
        self::assertGreaterThanOrEqual(1.0, $elapsed);
        self::assertLessThan(30.0, $elapsed, 'The worker waits the stall, not the 30 s the child is held.');
    }

    /**
     * A worker waits for its child to start, and gives the root its patience only once the
     * child is ready, so a start slower than the patience still deletes.
     */
    public function testAWorkerWaitsForASlowStart(): void
    {
        $child = $this->child(
            'usleep(2_000_000);' . self::READY
            . 'echo json_encode(["survey" => "state", "state" => "present"]), "\n";'
            . 'echo json_encode(["survey" => "deleted", "key" => "file:1", "outcome" => "deleted"]), "\n";'
            . 'echo json_encode(["survey" => "done"]), "\n";',
        );
        $survey = new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), ProbeGuardFactory::probesEverything(), $child, '--', 1.0, 1.0, 20.0);

        $answer = $survey->delete(['root' => ['root' => $this->base, 'volume' => 'serial:1', 'paths' => ['file:1' => 'a']]])['root'];

        self::assertSame(TrashRootJudgment::PRESENT, $answer->state);
        self::assertSame(TrashSurveyAnswer::DELETED, $answer->outcome('file:1'));
    }

    /** A question that asks for volumes gets the volume of each present copy's folder. */
    public function testTheChildNamesTheVolumeOfEachPresentCopy(): void
    {
        mkdir($this->base . '/vol/.trash', 0777, true);
        file_put_contents($this->base . '/vol/.trash/a.mkv', 'x');
        $volume = (new VolumeIdentity())->of($this->base . '/vol/.trash');
        if ($volume === null) {
            self::markTestSkipped('This filesystem names no volume.');
        }

        $answer = $this->survey(patience: 20.0)->ask(['root' => ['root' => $this->base . '/vol/.trash', 'volume' => null, 'volumes' => true, 'paths' => [
            'file:1' => $this->base . '/vol/.trash/a.mkv',
            'file:2' => $this->base . '/vol/.trash/b.mkv',
        ]]])['root'];

        self::assertSame(['file:1' => $volume, 'file:2' => null], $answer->volumes);
    }

    /**
     * A request shares the guard's mark, so the next request reads a marked root as silent at
     * once, without starting a child. The mark comes from a child that says its root is silent,
     * which the request hears whatever the start cost, so no load can fail this test.
     */
    public function testAMarkedRootIsNotAskedAgain(): void
    {
        $guard = ProbeGuardFactory::probesEverything();
        $root = $this->base . '/held/.trash';
        $question = ['held' => ['root' => $root, 'volume' => 'serial:1', 'paths' => ['file:1' => $root . '/a.mkv']]];

        $this->survey($this->child(self::SAYS_SILENT), 20.0, $guard)->ask($question);

        self::assertTrue($guard->isMarked($root));
        $startedAt = hrtime(true);
        $answer = $this->survey($this->child('echo "never asked";'), 20.0, $guard)->ask($question)['held'];
        self::assertSame(TrashSurveyAnswer::SILENT, $answer->state);
        self::assertTrue($answer->volumeRecorded);
        self::assertLessThan(0.3, (hrtime(true) - $startedAt) / 1e9, 'A marked root starts no child.');
    }

    /**
     * A root whose child started and was held past the patience marks its storage, and a child
     * that did not start in time marks nothing. A request waits only its patience from the
     * spawn, so which of the two a run meets depends on the start. Each run checks the rule for
     * what it met, and asks again until a child has started in time, so a loaded machine slows
     * the test rather than failing it. Beside 48 busy processes on 2026-11-12, one try failed
     * in 16 of 64 class runs.
     */
    public function testARootThatRunsOutOfPatienceIsMarked(): void
    {
        $root = $this->base . '/held/.trash';
        $question = ['held' => ['root' => $root, 'volume' => 'serial:1', 'paths' => ['file:1' => $root . '/a.mkv']]];
        $notStarted = 'The trash survey did not start in time for ' . $root . '. It counts as not answering.';

        for ($try = 1; $try <= self::START_TRIES; $try++) {
            $guard = ProbeGuardFactory::probesEverything();
            $logger = new SpyLogger();
            $survey = new TrashSurvey($this->locations(), $logger, $guard, $this->child(self::READY . 'usleep(30_000_000);'), '--', 3.0);

            $survey->ask($question);

            if ($guard->isMarked($root)) {
                self::assertSame(['Trash folder stopped answering: ' . $root], $logger->messagesAt(LogLevel::Warning));

                return;
            }
            // A child that started too late to ask for 250 ms marks nothing either.
            self::assertContains(
                $logger->messagesAt(LogLevel::Warning)[0] ?? '',
                [$notStarted, 'Trash folder stopped answering: ' . $root],
            );
        }
        self::fail('No child asked its root long enough to mark it in ' . self::START_TRIES . ' tries.');
    }

    /**
     * A child that says its root is silent, as one does for a Windows share whose server stopped
     * answering and whose calls then fail at once, makes the root silent and marks its storage,
     * so Forget leaves its copies and the next request does not ask.
     */
    public function testAChildThatSaysItsRootIsSilentMarksItsStorage(): void
    {
        $guard = ProbeGuardFactory::probesEverything();
        $root = $this->base . '/silent/.trash';
        $child = $this->child('echo json_encode(["survey" => "state", "state" => "silent"]), "\n", json_encode(["survey" => "done"]), "\n";');

        $answer = $this->survey($child, 20.0, $guard)->ask(['silent' => ['root' => $root, 'volume' => 'serial:1', 'paths' => ['file:1' => $root . '/a.mkv']]])['silent'];

        self::assertTrue($answer->isSilent());
        self::assertTrue($answer->copyUnreachable('file:1'));
        self::assertTrue($guard->isMarked($root));
    }

    /** No server answers for a drive letter or a local folder, so neither is ever a silent server. */
    public function testOnlyAShareServerThatTimesOutIsSilent(): void
    {
        self::assertFalse(ShareRootCheck::serverSilent('C:'));
        self::assertFalse(ShareRootCheck::serverSilent($this->base . '/local/.trash'));
        self::assertFalse(ShareRootCheck::serverSilent('//no-such-host.invalid/share/.trash'));
    }

    /**
     * The survey's wait is a child's, so marking its silent shares spends nothing from the
     * guard's window budget, and a local disk not yet proven fast is still asked afterwards.
     * The children say their roots are silent, which the request hears whatever the start cost.
     */
    public function testSilentTrashFoldersLeaveALocalDiskAnswering(): void
    {
        $mounts = $this->base . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n//h/a /mnt/a cifs rw 0 0\n//h/b /mnt/b cifs rw 0 0\n");
        $guard = new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new InProcessDiskQuestions(), new MountTable($mounts), HostPlatform::Linux);
        $survey = $this->survey($this->child(self::SAYS_SILENT), 20.0, $guard);

        $survey->ask([
            'a' => ['root' => '/mnt/a/.trash', 'volume' => null, 'paths' => ['file:1' => '/mnt/a/.trash/x.mkv']],
            'b' => ['root' => '/mnt/b/.trash', 'volume' => null, 'paths' => ['file:2' => '/mnt/b/.trash/y.mkv']],
        ]);

        self::assertSame(['/mnt/a', '/mnt/b'], array_keys($guard->markedRoots()));
        self::assertFalse($guard->fileExists('/srv/no-such-folder/x.mkv'), 'The local disk is asked.');
    }

    /** Delete and the volume record run in workers, so they ask a marked root and never mark it. */
    public function testAWorkerAsksAMarkedRootAndNeverMarksOne(): void
    {
        mkdir($this->base . '/kept/.trash', 0777, true);
        file_put_contents($this->base . '/kept/.trash/a.mkv', 'x');
        $root = $this->base . '/kept/.trash';
        $guard = ProbeGuardFactory::skipping($root);
        self::assertTrue($guard->isMarked($root));

        $answer = $this->survey(patience: 20.0, guard: $guard)->ask(['root' => ['root' => $root, 'volume' => null, 'volumes' => true, 'paths' => ['file:1' => $root . '/a.mkv']]])['root'];
        self::assertTrue($answer->isPresent());

        $quiet = ProbeGuardFactory::probesEverything();
        $stalled = new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), $quiet, $this->child(self::READY . 'usleep(30_000_000);'), '--', 0.5, 1.0, 1.0);
        $stalled->delete(['root' => ['root' => $this->base . '/held', 'volume' => null, 'paths' => ['file:1' => 'a']]]);
        self::assertFalse($quiet->isMarked($this->base . '/held'));
    }

    /**
     * The wait can reach its last deadline between the caller's look at the clock and this one,
     * so a child whose deadline has passed is not read, and nothing reaches `stream_select()`.
     */
    public function testCollectingAfterTheLastDeadlineWaitsForNothing(): void
    {
        $output = fopen('php://memory', 'r');
        self::assertIsResource($output);
        $children = ['root' => [
            'process' => $output, 'output' => $output, 'buffer' => '', 'state' => TrashSurveyAnswer::SILENT,
            'present' => [], 'volumes' => [], 'outcomes' => [], 'done' => false, 'askedAt' => null,
            'answered' => false, 'deadline' => hrtime(true) - 1, 'stall' => 0, 'recorded' => false,
        ]];
        $survey = $this->survey();
        $startedAt = hrtime(true);

        (new \ReflectionMethod(TrashSurvey::class, 'collect'))->invokeArgs($survey, [&$children, 0.5]);

        self::assertLessThan(0.4, (hrtime(true) - $startedAt) / 1e9, 'Nothing is waited for.');
        fclose($output);
    }

    /** A child that never answers is silent once the patience runs out, and the request moves on. */
    public function testAChildThatNeverAnswersIsSilentAfterThePatience(): void
    {
        $child = $this->child('usleep(30_000_000);');
        $startedAt = hrtime(true);

        $answers = $this->survey($child, 0.5)->ask(['held' => ['root' => $this->base . '/held/.trash', 'volume' => null, 'paths' => ['file:1' => $this->base . '/held/.trash/a.mkv']]]);

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertSame(TrashSurveyAnswer::SILENT, $answers['held']->state);
        self::assertTrue($answers['held']->isUnreachable());
        self::assertNull($answers['held']->copyPresent('file:1'));
        self::assertGreaterThanOrEqual(0.5, $elapsed);
        self::assertLessThan(5.0, $elapsed, 'The request waits out its patience, not the child.');
    }

    /**
     * A child that never starts asking leaves its root silent for this request and marks
     * nothing, because a slow start is not a silent root. With three busy processes per core on
     * 2026-11-12, a start passed the 3 s patience for 292 of 320 children.
     */
    public function testAChildThatDoesNotStartInTimeMarksNothing(): void
    {
        $guard = ProbeGuardFactory::probesEverything();
        $logger = new SpyLogger();
        $root = $this->base . '/slow/.trash';
        $survey = new TrashSurvey($this->locations(), $logger, $guard, $this->child('usleep(30_000_000);'), '--', 0.5);

        $answer = $survey->ask(['slow' => ['root' => $root, 'volume' => 'serial:1', 'paths' => ['file:1' => $root . '/a.mkv']]])['slow'];

        self::assertSame(TrashSurveyAnswer::SILENT, $answer->state);
        self::assertFalse($guard->isMarked($root));
        self::assertSame(['The trash survey did not start in time for ' . $root . '. It counts as not answering.'], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A share that goes silent after its root answered leaves the copies the child had not
     * reached with no answer, which the Trash page shows as not reachable.
     *
     * The question asks for volumes, as a worker's does, so the child has a minute to start and
     * the wait for the next copy begins at its last line. A child that a loaded machine starts
     * late still answers, which a request's patience, counted from the start, did not allow. The
     * child writes both lines in one write, so the survey reads them together.
     */
    public function testACopyTheChildHadNotReachedHasNoAnswer(): void
    {
        $child = $this->child(
            'echo json_encode(["survey" => "state", "state" => "present"]) . "\n" . json_encode(["survey" => "copy", "key" => "file:1", "present" => true]) . "\n";'
            . 'flush(); usleep(30_000_000);',
        );
        $survey = new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), ProbeGuardFactory::probesEverything(), $child, '--', 1.0, 1.0, 60.0);

        $answer = $survey->ask(['root' => ['root' => $this->base, 'volume' => null, 'paths' => ['file:1' => 'a', 'file:2' => 'b'], 'volumes' => true]])['root'];

        self::assertTrue($answer->isPresent());
        self::assertTrue($answer->copyPresent('file:1'));
        self::assertNull($answer->copyPresent('file:2'));
    }

    /**
     * Each root gets a child of its own, so one held root does not hold the answer about another.
     * The held child is started and read first and never answers, and the test reads until the free
     * one has. However slow a start is, only a survey that waits for one child at a time fails here.
     */
    public function testAHeldRootDoesNotHoldAnother(): void
    {
        $survey = $this->survey($this->child(
            'if (str_ends_with(json_decode(stream_get_contents(STDIN), true)["root"], "held")) { usleep(120_000_000); }'
            . 'echo json_encode(["survey" => "state", "state" => "present"]), "\n", json_encode(["survey" => "done"]), "\n";',
        ));
        $giveUp = hrtime(true) + 60_000_000_000;
        $children = [];
        $ends = [];
        foreach (['held', 'free'] as $name) {
            $child = (new \ReflectionMethod(TrashSurvey::class, 'start'))->invoke($survey, ['root' => $this->base . '/' . $name]);
            self::assertIsArray($child);
            $process = $child['process'] ?? null;
            $output = $child['output'] ?? null;
            self::assertIsResource($process);
            self::assertIsResource($output);
            $ends[] = ['process' => $process, 'output' => $output];
            $children[$name] = $child + [
                'buffer' => '', 'state' => TrashSurveyAnswer::SILENT, 'present' => [], 'volumes' => [], 'outcomes' => [],
                'done' => false, 'askedAt' => null, 'answered' => false, 'deadline' => $giveUp, 'stall' => 0, 'recorded' => false,
            ];
        }

        $collect = new \ReflectionMethod(TrashSurvey::class, 'collect');
        while (!$children['free']['done'] && hrtime(true) < $giveUp) {
            $collect->invokeArgs($survey, [&$children, 1.0]);
        }
        $states = [$children['held']['done'], $children['free']['state']];
        PathAnswerChild::end($ends);

        self::assertSame([false, TrashRootJudgment::PRESENT], $states);
    }

    /** A child that cannot start is silent, so its copies stay listed and nothing is deleted on its word. */
    public function testAChildThatCannotStartIsSilent(): void
    {
        $survey = new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), ProbeGuardFactory::probesEverything(), [$this->base . '/no-such-php'], patienceSeconds: 1.0);

        $answer = $survey->ask(['root' => ['root' => $this->base, 'volume' => null, 'paths' => []]])['root'];

        self::assertSame(TrashSurveyAnswer::SILENT, $answer->state);
    }

    /** The child's side reads one question and writes that it is ready, its state, its copies and a closing line. */
    public function testTheChildSideWritesOneLinePerAnswer(): void
    {
        file_put_contents($this->base . '/a.mkv', 'x');
        $question = json_encode(['root' => $this->base, 'volume' => null, 'claimed' => false, 'configured' => [], 'paths' => ['file:1' => $this->base . '/a.mkv', 'copy:2' => $this->base . '/b.srt']]);

        [$code, $lines] = $this->answer((string) $question);

        self::assertSame(0, $code);
        self::assertSame([
            ['survey' => 'ready'],
            ['survey' => 'state', 'state' => 'present'],
            ['survey' => 'copy', 'key' => 'file:1', 'present' => true],
            ['survey' => 'copy', 'key' => 'copy:2', 'present' => false],
            ['survey' => 'done'],
        ], $lines);
    }

    /** A claimed root is offline, and a question the child cannot read exits 2 with no answer. */
    public function testTheChildSideHonorsTheClaimAndRefusesABadQuestion(): void
    {
        $question = json_encode(['root' => PathNormalizer::normalize($this->base . '/gone/.trash'), 'volume' => null, 'claimed' => true, 'configured' => [], 'paths' => []]);

        self::assertSame([0, [['survey' => 'ready'], ['survey' => 'state', 'state' => 'offline'], ['survey' => 'done']]], $this->answer((string) $question));
        self::assertSame([2, []], $this->answer('not json'));
        self::assertSame([2, []], $this->answer('{"volume":null}'));
    }

    public function testAnAnswerReadsItsState(): void
    {
        self::assertTrue((new TrashSurveyAnswer(TrashRootJudgment::PRESENT))->isPresent());
        self::assertFalse((new TrashSurveyAnswer(TrashRootJudgment::PRESENT))->isUnreachable());
        self::assertTrue((new TrashSurveyAnswer(TrashRootJudgment::GONE))->isGone());
        self::assertFalse((new TrashSurveyAnswer(TrashRootJudgment::GONE))->isUnreachable());
        self::assertTrue((new TrashSurveyAnswer(TrashRootJudgment::OFFLINE))->isUnreachable());
        self::assertTrue((new TrashSurveyAnswer(TrashSurveyAnswer::SILENT))->isUnreachable());
        self::assertFalse((new TrashSurveyAnswer(TrashRootJudgment::PRESENT, ['k' => false]))->copyPresent('k'));
    }

    /**
     * @param (\Closure(): bool)|null $stillPresent
     * @return array{int, list<array<mixed>>}
     */
    private function answer(string $question, ?\Closure $stillPresent = null): array
    {
        $input = fopen('php://memory', 'w+b');
        $output = fopen('php://memory', 'w+b');
        self::assertIsResource($input);
        self::assertIsResource($output);
        fwrite($input, $question);
        rewind($input);

        $code = TrashSurvey::answer($input, $output, new TrashRootJudgment(new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB)), $stillPresent);
        rewind($output);
        $lines = [];
        foreach (explode("\n", trim((string) stream_get_contents($output))) as $line) {
            if ($line !== '') {
                $decoded = json_decode($line, true);
                self::assertIsArray($decoded);
                $lines[] = $decoded;
            }
        }

        return [$code, $lines];
    }

    /**
     * A child of the test's own, which reads its question and then runs `$body`. It runs as
     * `php -r`, the survey's script argument then being `--`, so no file of the test's is open.
     * A running Windows PHP holds its script, and a child the survey ended can still hold it
     * when the test removes its folder.
     *
     * On Windows it waits 200 ms before it exits, as `bin/trash-survey.php` does, because
     * Windows can drop a socket write still in flight when its writer exits. Under load on
     * 2026-11-12, 89 of 1,920 children that exited at once lost every line, and none of 1,920
     * that waited did.
     *
     * @return non-empty-list<string>
     */
    private function child(string $body): array
    {
        $linger = HostPlatform::current() === HostPlatform::Windows ? 'usleep(200_000);' : '';

        return [PHP_BINARY, '-r', (str_contains($body, 'STDIN') ? '' : 'stream_get_contents(STDIN);') . $body . $linger];
    }

    /** @param non-empty-list<string>|null $child A child of {@see child()}, or the real one. */
    private function survey(?array $child = null, float $patience = 3.0, ?UnreachableRootGuard $guard = null): TrashSurvey
    {
        return new TrashSurvey($this->locations(), self::createStub(LoggerInterface::class), $guard ?? ProbeGuardFactory::probesEverything(), $child ?? [PHP_BINARY], $child === null ? TrashSurvey::SCRIPT : '--', $patience);
    }

    private function locations(): \App\Library\Cleanup\TrashLocations
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn('');

        return TrashLocationsFactory::forConfig($config);
    }

    /** The child deletes the copies it is handed, so a name that is not UTF-8 reaches it byte for byte. */
    public function testACopyThatIsNotUtf8ReachesTheChildByteForByte(): void
    {
        $input = fopen('php://temp', 'w+b');
        $output = fopen('php://temp', 'w+b');
        self::assertIsResource($input);
        self::assertIsResource($output);
        fwrite($input, (string) Json::encodeStored(['root' => $this->base, 'volume' => null, 'paths' => ["file:1" => $this->base . "/Film \xE9.mkv"]]));
        rewind($input);

        self::assertSame(0, TrashSurvey::answer($input, $output));

        rewind($output);
        self::assertStringContainsString('"survey":"done"', (string) stream_get_contents($output));
        $echo = $this->child('$asked = stream_get_contents(STDIN); echo json_encode(["survey" => "ready"]), "\n", json_encode(["survey" => "state", "state" => str_contains($asked, "Film \xE9.mkv") ? "present" : "silent"]), "\n", json_encode(["survey" => "done"]), "\n";');
        $answer = $this->survey($echo, patience: 20.0)->ask(['root' => ['root' => $this->base, 'volume' => null, 'paths' => ['file:1' => $this->base . "/Film \xE9.mkv"]]])['root'];
        self::assertSame(TrashRootJudgment::PRESENT, $answer->state);
    }
}
