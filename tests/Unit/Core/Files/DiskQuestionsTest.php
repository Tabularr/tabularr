<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DiskOps;
use App\Core\Files\DiskQuestions;
use App\Core\Files\ShareWatch;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A request asks a share from children and never waits longer than its patience, however long
 * a child is held. A test cannot hold a real share, so a held child is a script of the test's
 * own that sleeps where `bin/disk-answer.php` would wait in the kernel.
 *
 * Every child starts under {@see PhpCliCommand::prefix()}, as the app's own do, so the tests
 * also run under the bundled FrankenPHP, whose `PHP_BINARY` needs its `php-cli` argument.
 *
 * A request's patience counts the child's start, and a Windows child start under load can take
 * longer than any short patience. So a test that times a short patience asks a child that has
 * already answered a first batch, and a test that waits for a new child to answer gives it
 * {@see START_PATIENCE_SECONDS}.
 */
final class DiskQuestionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * How long a test waits for a new child to answer. A request returns once its children
     * answer, so a passing test waits no longer for a larger figure. Beside 96 busy processes on
     * 2026-11-12, a Windows child start took a median of 6 s.
     */
    private const float START_PATIENCE_SECONDS = 60.0;

    /**
     * The sleep a held child ends with, three times the wait in {@see tearDown()}. A child the
     * code under test fails to end still holds its script when the leak check runs, so the
     * check still fails. A child that exits by itself sooner would pass it.
     */
    private const string HOLD = "usleep(180_000_000);\n";

    /** @var list<string> The child scripts this test wrote, see {@see childScript()}. */
    private array $childScripts = [];

    /**
     * Waits until every child this test ended has let go of its script. A Windows child that
     * is ended keeps its script open until it exits, and
     * {@see \App\Core\Files\PathAnswerChild::end()} waits 0.2 s for that, which a loaded
     * machine overruns. The leak check would then fail. An unlink of a file a process still
     * holds can succeed and leave the file pending deletion, which no stat finds and the
     * folder still lists, so the wait is for the folder to stop listing it.
     */
    #[\Override]
    protected function tearDown(): void
    {
        $scripts = $this->childScripts;
        $this->childScripts = [];
        if (HostPlatform::current() !== HostPlatform::Windows) {
            return;
        }
        $deadline = hrtime(true) + (int) (self::START_PATIENCE_SECONDS * 1e9);
        foreach ($scripts as $script) {
            while (in_array(basename($script), scandir(dirname($script)) ?: [], true) && hrtime(true) < $deadline) {
                @unlink($script);
                usleep(50_000);
            }
        }
    }

    /** The real child answers every question, and a name that is not UTF-8 survives the trip. */
    public function testTheRealChildAnswersEveryQuestion(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions');
        file_put_contents($folder . '/a.mkv', 'abcdef');
        mkdir($folder . '/Season 1');

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), patienceSeconds: self::START_PATIENCE_SECONDS))->ask([$folder => [
            [DiskOps::IS_FILE, $folder . '/a.mkv'],
            [DiskOps::IS_DIR, $folder . '/Season 1'],
            [DiskOps::STAT, $folder . '/a.mkv'],
            [DiskOps::STAT, $folder . '/missing.mkv'],
            [DiskOps::READ, $folder . '/a.mkv', 3],
            [DiskOps::LIST, $folder],
            [DiskOps::REALPATH, $folder . '/missing.mkv'],
            ['unlink', $folder . '/a.mkv'],
        ]])[$folder];

        self::assertTrue($result['finished']);
        $answers = $result['answers'];
        self::assertTrue($answers[0]);
        self::assertTrue($answers[1]);
        self::assertSame(['type' => 'file', 'size' => 6, 'mtime' => (int) filemtime($folder . '/a.mkv')], $answers[2]);
        self::assertFalse($answers[3]);
        self::assertSame('abc', $answers[4]);
        $listed = $answers[5];
        self::assertIsArray($listed);
        sort($listed);
        self::assertSame(['Season 1', 'a.mkv'], $listed);
        self::assertFalse($answers[6]);
        self::assertFalse($answers[7], 'A question the child does not know is refused.');
        self::assertFileExists($folder . '/a.mkv');
    }

    /**
     * The child holds none of the files this process had open. A watch lives up to 5 minutes,
     * and would keep each of them open as long. The child reads each held number among its
     * own descriptors.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheChildHoldsNoDescriptorThisProcessHadOpen(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-held');
        $held = $folder . '/held.mkv';
        file_put_contents($held, 'held');
        $handles = [];
        for ($i = 0; $i < 12; $i++) {
            $handle = fopen($held, 'r');
            self::assertIsResource($handle);
            $handles[] = $handle;
        }
        $questions = [];
        foreach (scandir('/proc/self/fd') ?: [] as $name) {
            if (ctype_digit($name) && @readlink('/proc/self/fd/' . $name) === realpath($held)) {
                $questions[] = [DiskOps::REALPATH, '/proc/self/fd/' . $name];
            }
        }
        self::assertCount(12, $questions);

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), patienceSeconds: self::START_PATIENCE_SECONDS))->ask([$folder => $questions])[$folder];
        foreach ($handles as $handle) {
            fclose($handle);
        }

        self::assertTrue($result['finished']);
        self::assertNotContains(realpath($held), $result['answers']);
    }

    /**
     * A false answer waits for the share root, because a silent or unmounted share fails its
     * calls at once. With the root not answering, the request learns nothing about the path
     * and moves on after its patience, while a true answer before it still arrives. The child
     * answers a first batch before the timed one, so its start is not timed.
     */
    public function testAFalseAnswerWaitsForTheShareRoot(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-root');
        $share = $folder . '/unmounted';
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), patienceSeconds: self::START_PATIENCE_SECONDS, reuseChildren: true);
        self::assertTrue($disk->ask([$share => [[DiskOps::IS_DIR, $folder]]])[$share]['finished'], 'The child started.');
        $startedAt = hrtime(true);

        $result = $disk->ask([$share => [
            [DiskOps::IS_DIR, $folder],
            [DiskOps::IS_FILE, $share . '/a.mkv'],
        ]], patienceSeconds: 1.0)[$share];

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertFalse($result['finished']);
        self::assertSame([0 => true], $result['answers'], 'The false answer is withheld while the root does not open.');
        self::assertGreaterThanOrEqual(1.0, $elapsed);
        self::assertLessThan(5.0, $elapsed, 'The request waits out its patience, not the child.');
    }

    /**
     * A child that never answers is unfinished once the patience runs out, and the request moves
     * on. The child answers a first batch in full and holds the second after one answer, so only
     * the second is timed, against a child that has started.
     */
    public function testAHeldChildIsUnfinishedAfterThePatience(): void
    {
        $script = $this->childScript('disk-questions-held', "<?php\nfgets(STDIN);\n"
            . "echo json_encode(['i' => 0, 'v' => true]), \"\\n\", json_encode(['done' => true]), \"\\n\";\nflush();\n"
            . "fgets(STDIN);\necho json_encode(['i' => 0, 'v' => true]), \"\\n\";\nflush();\n" . self::HOLD);
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, self::START_PATIENCE_SECONDS, true);
        $first = $disk->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];
        self::assertTrue($first['finished']);
        self::assertNotNull($first['askedSeconds'] ?? null, 'A child that wrote had started.');
        $startedAt = hrtime(true);

        $result = $disk->ask(['share' => [
            [DiskOps::IS_FILE, '/a'],
            [DiskOps::IS_FILE, '/b'],
        ]], patienceSeconds: 0.5)['share'];

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertFalse($result['finished']);
        self::assertSame([0 => true], $result['answers'], 'An answer that arrived in time is kept.');
        self::assertGreaterThanOrEqual(0.5, $elapsed);
        self::assertLessThan(5.0, $elapsed, 'The request waits out its patience, not the child.');
    }

    /**
     * The patience counts from the call, so the time spent starting a child is part of it. The
     * child reads its 1 MiB of questions only after 1.5 s, which holds the write that starts it
     * past the 0.3 s patience, and the answer it gives at once after that is not waited for.
     */
    public function testThePatienceCountsTheChildsStart(): void
    {
        $script = $this->childScript('disk-questions-slow-start', "<?php\nusleep(1_500_000);\nfgets(STDIN);\n"
            . "echo json_encode(['i' => 0, 'v' => true]), \"\\n\";\nflush();\n" . self::HOLD);
        $startedAt = hrtime(true);

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, 0.3))->ask(['share' => [
            [DiskOps::IS_FILE, '/' . str_repeat('a', 1 << 20)],
        ]])['share'];

        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        self::assertGreaterThanOrEqual(1.5, $elapsed, 'The child held its start for 1.5 s.');
        self::assertFalse($result['finished']);
        self::assertSame([], $result['answers'], 'An answer after the patience is not waited for.');
        self::assertNull($result['askedSeconds'] ?? null, 'A child that wrote nothing in time had not started.');
    }

    /**
     * A child that cannot start leaves its questions unanswered. Windows refuses the spawn, which
     * is one warning and `couldNotStart`. A POSIX shell starts and then fails the exec, which
     * reads as a child that never wrote.
     */
    public function testAChildThatCannotStartIsUnfinished(): void
    {
        $logger = new SpyLogger();
        $result = (new DiskQuestions($logger, [sys_get_temp_dir() . '/no-such-php'], patienceSeconds: 1.0))->ask(['share' => [[DiskOps::IS_FILE, '/a']]]);

        $windows = HostPlatform::current() === HostPlatform::Windows;
        self::assertSame(
            ['share' => ['answers' => [], 'finished' => false, 'askedSeconds' => null] + ($windows ? ['couldNotStart' => true] : [])],
            $result,
        );
        self::assertSame(
            $windows ? ['Could not start the disk question child for share, so this request has no answer about it.'] : [],
            $logger->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * A child still asking once the patience runs out comes back as a watch when the caller keeps
     * it. The watch waits without blocking, and reads true once the child has its answers.
     */
    public function testAKeptChildIsAWatchThatFinishesWhenItsShareAnswers(): void
    {
        $flag = $this->createTemporaryDirectory('disk-questions-watch-flag') . '/answers';
        $script = $this->childScript('disk-questions-watch', "<?php\nstream_get_contents(STDIN);\n"
            . "while (!is_file(" . var_export($flag, true) . ")) { usleep(20_000); }\n"
            . "echo json_encode(['i' => 0, 'v' => true]), \"\\n\", json_encode(['done' => true]), \"\\n\";\n"
            // Windows can drop a socket write still in flight when the writer exits.
            . "usleep(200_000);\n");

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, 0.3))->ask(['share' => [[DiskOps::IS_FILE, '/a']]], true)['share'];

        self::assertFalse($result['finished']);
        $watch = $result['watch'] ?? null;
        self::assertInstanceOf(ShareWatch::class, $watch);
        $startedAt = hrtime(true);
        self::assertNull($watch->poll());
        self::assertLessThan(0.1, (hrtime(true) - $startedAt) / 1e9, 'Reading a watch never waits.');

        touch($flag);
        self::assertTrue(self::pollUntilSettled($watch));
        $watch->end();
    }

    /** A child that ends without its answers gave up on the share, and its watch reads false. */
    public function testAWatchOfAChildThatGaveUpReadsFalse(): void
    {
        $script = $this->childScript('disk-questions-gave-up', "<?php\nstream_get_contents(STDIN);\nusleep(600_000);\nexit(1);\n");

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, 0.2))->ask(['share' => [[DiskOps::IS_FILE, '/a']]], true)['share'];

        $watch = $result['watch'] ?? null;
        self::assertInstanceOf(ShareWatch::class, $watch);
        self::assertFalse(self::pollUntilSettled($watch));
        $watch->end();
    }

    /**
     * A child that wrote nothing by the end of the patience never started asking, so the result
     * says it asked for no time, and the guard does not blame its share.
     */
    public function testAChildThatWroteNothingHadNotStarted(): void
    {
        $script = $this->childScript('disk-questions-unstarted', "<?php\nstream_get_contents(STDIN);\n" . self::HOLD);

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, 0.2))->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];

        self::assertFalse($result['finished']);
        self::assertArrayHasKey('askedSeconds', $result);
        self::assertNull($result['askedSeconds'] ?? null);
    }

    /** A caller that does not keep its children gets no watch. */
    public function testAnUnkeptChildIsEnded(): void
    {
        $script = $this->childScript('disk-questions-unkept', "<?php\nstream_get_contents(STDIN);\n" . self::HOLD);

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, 0.2))->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];

        self::assertArrayNotHasKey('watch', $result);
    }

    /**
     * A child that answered every question is asked again for the same share, so a later
     * request starts no process. Another share gets a child of its own.
     */
    public function testAChildThatAnsweredIsAskedAgainForTheSameShare(): void
    {
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $this->pidScript(), self::START_PATIENCE_SECONDS, true);

        $first = $disk->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];
        $second = $disk->ask(['share' => [[DiskOps::IS_FILE, '/b'], [DiskOps::IS_FILE, '/c']]])['share'];
        $other = $disk->ask(['other' => [[DiskOps::IS_FILE, '/d']]])['other'];

        self::assertTrue($first['finished']);
        self::assertTrue($second['finished']);
        self::assertSame([$first['answers'][0], $first['answers'][0]], $second['answers'], 'The same child answered both batches.');
        self::assertTrue($other['finished']);
        self::assertNotSame($first['answers'][0], $other['answers'][0]);
    }

    /**
     * A kept child that exits as it is asked is replaced within the same request, so a child
     * that ended between two requests never reads as a share that did not answer.
     */
    public function testAKeptChildThatExitsAsItIsAskedIsReplaced(): void
    {
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $this->pidScript(exitOnBatch: 2), self::START_PATIENCE_SECONDS, true);

        $first = $disk->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];
        $second = $disk->ask(['share' => [[DiskOps::IS_FILE, '/b']]])['share'];

        self::assertTrue($first['finished']);
        self::assertTrue($second['finished'], 'The new child answered in place of the one that exited.');
        self::assertNotSame($first['answers'][0], $second['answers'][0]);
    }

    /**
     * A kept child past its reuse window is ended by the sweep the web kernel runs after each
     * request, and by the next question, so the next request starts a new one.
     */
    public function testAKeptChildPastItsWindowIsEndedAndReplaced(): void
    {
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $this->pidScript(), self::START_PATIENCE_SECONDS, true, 0.2);

        $first = $disk->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];
        $soon = $disk->ask(['share' => [[DiskOps::IS_FILE, '/b']]])['share'];
        usleep(300_000);
        DiskQuestions::endStaleChildren();
        $later = $disk->ask(['share' => [[DiskOps::IS_FILE, '/c']]])['share'];

        self::assertSame($first['answers'][0], $soon['answers'][0], 'Asked within its window, the child answered again.');
        self::assertTrue($later['finished']);
        self::assertNotSame($first['answers'][0], $later['answers'][0], 'Past its window, a new child answered.');
    }

    /** A kept child that has already exited is not asked, and a new one answers. */
    public function testAKeptChildThatHasExitedIsNotAsked(): void
    {
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $this->pidScript(exitAfterBatch: 1), self::START_PATIENCE_SECONDS, true);

        $first = $disk->ask(['share' => [[DiskOps::IS_FILE, '/a']]])['share'];
        usleep(500_000);
        $second = $disk->ask(['share' => [[DiskOps::IS_FILE, '/b']]])['share'];

        self::assertTrue($first['finished']);
        self::assertTrue($second['finished']);
        self::assertNotSame($first['answers'][0], $second['answers'][0]);
    }

    /**
     * A kept real child answers a later batch from the disk, not from PHP's realpath and stat
     * caches, so a share that stopped answering is asked rather than remembered.
     */
    public function testAKeptRealChildAsksTheDiskAgain(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-again');
        $file = $folder . '/a.mkv';
        file_put_contents($file, 'abc');
        $disk = new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), patienceSeconds: self::START_PATIENCE_SECONDS, reuseChildren: true);

        $before = $disk->ask([$folder => [[DiskOps::REALPATH, $file], [DiskOps::STAT, $file]]])[$folder];
        file_put_contents($file, 'abcdef');
        $grown = $disk->ask([$folder => [[DiskOps::STAT, $file]]])[$folder];
        unlink($file);
        $after = $disk->ask([$folder => [[DiskOps::REALPATH, $file], [DiskOps::IS_FILE, $file]]])[$folder];

        self::assertTrue($before['finished']);
        self::assertIsString($before['answers'][0]);
        self::assertSame(3, is_array($before['answers'][1]) ? $before['answers'][1]['size'] : null);
        self::assertSame(6, is_array($grown['answers'][0]) ? $grown['answers'][0]['size'] : null);
        self::assertTrue($after['finished']);
        self::assertSame([false, false], $after['answers']);
    }

    /**
     * The real child exits once it has waited its idle seconds for questions, so a thread that
     * asks nothing more keeps no child. Windows waits for the end of its input alone.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testTheRealChildExitsOnceItWaitedForQuestions(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-idle');
        $pipes = [];
        $process = proc_open([...PhpCliCommand::prefix(), '-n', DiskQuestions::SCRIPT, $folder, '1', '1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([[DiskOps::IS_DIR, base64_encode($folder)]]) . "\n");
        $startedAt = hrtime(true);

        $output = (string) stream_get_contents($pipes[1]);
        $elapsed = (hrtime(true) - $startedAt) / 1e9;
        fclose($pipes[0]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process));
        self::assertSame("{\"ready\":true}\n{\"i\":0,\"v\":true}\n{\"done\":true}\n", $output);
        self::assertGreaterThan(0.8, $elapsed, 'The child waited for more questions.');
        self::assertLessThan(5.0, $elapsed, 'The child exited once it had waited its idle seconds.');
    }

    /**
     * The real child given no idle limit waits for the end of its input, so the idle limit
     * lives only in the registry the parent reads.
     */
    public function testTheRealChildWithNoIdleLimitWaitsForTheEndOfItsInput(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-no-limit');
        $pipes = [];
        $process = proc_open([...PhpCliCommand::prefix(), '-n', DiskQuestions::SCRIPT, $folder, '1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([[DiskOps::IS_DIR, base64_encode($folder)]]) . "\n");
        $first = fgets($pipes[1]) . fgets($pipes[1]) . fgets($pipes[1]);
        usleep(1_500_000);
        $runningAfterAWait = proc_get_status($process)['running'];
        fclose($pipes[0]);
        $rest = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame("{\"ready\":true}\n{\"i\":0,\"v\":true}\n{\"done\":true}\n", $first);
        self::assertTrue($runningAfterAWait, 'The child waited for more questions.');
        self::assertSame('', $rest);
        self::assertSame(0, proc_close($process));
    }

    /**
     * A child that speaks the real child's protocol and answers each question with its pid.
     *
     * @param int $exitOnBatch The batch it exits on unanswered, 0 for none.
     * @param int $exitAfterBatch The batch it exits after answering, 0 for none.
     */
    private function pidScript(int $exitOnBatch = 0, int $exitAfterBatch = 0): string
    {
        return $this->childScript('disk-questions-pid', "<?php\n\$n = 0;\n"
            . "while ((\$line = fgets(STDIN)) !== false) {\n"
            . "    \$n++;\n"
            . "    if (\$n === {$exitOnBatch}) { exit(0); }\n"
            . "    foreach (json_decode(\$line, true) as \$i => \$question) { echo json_encode(['i' => \$i, 'v' => getmypid()]), \"\\n\"; }\n"
            . "    echo json_encode(['done' => true]), \"\\n\";\n"
            . "    if (\$n === {$exitAfterBatch}) { break; }\n"
            . "}\n"
            // Windows can drop a socket write still in flight when the writer exits.
            . "usleep(200_000);\n");
    }

    /** Writes a child script of this test into a folder of its own, and returns its path. */
    private function childScript(string $prefix, string $source): string
    {
        $script = $this->createTemporaryDirectory($prefix) . '/child.php';
        file_put_contents($script, $source);
        $this->childScripts[] = $script;

        return $script;
    }

    /** A new watch runs the real child on one question and finishes once the share root answers. */
    public function testANewWatchAsksTheRealChild(): void
    {
        $folder = $this->createTemporaryDirectory('disk-questions-new-watch');

        $watch = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix()))->watch($folder, [DiskOps::IS_FILE, $folder . '/missing.mkv']);

        self::assertInstanceOf(ShareWatch::class, $watch);
        self::assertTrue(self::pollUntilSettled($watch));
        $watch->end();
        self::assertFalse($watch->poll(), 'An ended watch says nothing more.');
    }

    /**
     * A watch read a while after its share answered still says so. A Windows child that exits
     * before its output is read takes that output with it, so the watch read as one that gave
     * up and the share stayed marked. The share root here appears only after the child asked.
     */
    public function testAWatchReadLateAfterItsShareAnsweredFinishes(): void
    {
        $root = $this->createTemporaryDirectory('disk-questions-late-watch') . '/share';

        $watch = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix()))->watch($root, [DiskOps::IS_FILE, $root . '/missing.mkv']);
        self::assertInstanceOf(ShareWatch::class, $watch);
        usleep(500_000);
        self::assertNull($watch->poll(), 'The child waits for the share root.');

        mkdir($root);
        usleep(2_500_000);

        self::assertTrue(self::pollUntilSettled($watch), 'The answer is read after the child has had time to exit.');
        $watch->end();
    }

    /**
     * A Windows child that answered exits without waiting to be read, and its answer is still
     * read later. While it ran, every other thread and task process read its pid as a watch
     * that still waits, and held the share's mark although the share answered.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAWindowsChildThatAnsweredExitsBeforeItsWatchIsRead(): void
    {
        $root = $this->createTemporaryDirectory('disk-questions-exited-watch') . '/share';

        $watch = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix()))->watch($root, [DiskOps::IS_FILE, $root . '/missing.mkv']);
        self::assertInstanceOf(ShareWatch::class, $watch);
        $pid = $watch->pid();
        usleep(500_000);
        self::assertTrue(ProcessUtils::isAliveWithoutSpawning($pid), 'The child waits for the share root.');

        mkdir($root);
        self::waitForExit($pid);

        self::assertFalse(ProcessUtils::isAliveWithoutSpawning($pid), 'The child exits once it has answered, unread.');
        self::assertTrue($watch->poll(), 'The answer outlives the child.');
        $watch->end();
    }

    /** Waits for the process `$pid` to exit, for at most {@see START_PATIENCE_SECONDS}. */
    private static function waitForExit(int $pid): void
    {
        $deadline = hrtime(true) + (int) (self::START_PATIENCE_SECONDS * 1e9);
        while (ProcessUtils::isAliveWithoutSpawning($pid) === true && hrtime(true) < $deadline) {
            usleep(50_000);
        }
    }

    /** Polls a watch until it settles, for at most {@see START_PATIENCE_SECONDS}. */
    private static function pollUntilSettled(ShareWatch $watch): ?bool
    {
        $deadline = hrtime(true) + (int) (self::START_PATIENCE_SECONDS * 1e9);
        while (($state = $watch->poll()) === null && hrtime(true) < $deadline) {
            usleep(20_000);
        }

        return $state;
    }

    /** A question names its path byte for byte, so a name that is not UTF-8 neither empties its batch nor asks about another file. */
    public function testAPathThatIsNotUtf8ReachesTheChildByteForByte(): void
    {
        $script = $this->childScript('disk-questions-bytes', "<?php\n\$questions = json_decode((string) fgets(STDIN), true);\n"
            . "foreach (is_array(\$questions) ? \$questions : [] as \$i => \$question) { echo json_encode(['i' => \$i, 'v' => ['s' => \$question[1]]]), \"\\n\"; }\n"
            . "echo json_encode(['done' => true]), \"\\n\";\nusleep(200_000);\n");
        $paths = ["/mnt/Film \xE9.mkv", "/mnt/Film \xE8.mkv", '/mnt/Amélie.mkv'];

        $result = (new DiskQuestions(new SpyLogger(), PhpCliCommand::prefix(), $script, self::START_PATIENCE_SECONDS))
            ->ask(['/mnt' => array_map(static fn(string $path): array => [DiskOps::IS_FILE, $path], $paths)])['/mnt'];

        self::assertTrue($result['finished']);
        self::assertSame($paths, $result['answers']);
    }
}
