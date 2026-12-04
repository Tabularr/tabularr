<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Logging\FileLogMarker;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Logging\TaskLogStitcher;
use PHPUnit\Framework\TestCase;

final class TaskLogStitcherTest extends TestCase
{
    private const string DIVIDER = '--------------------------------------------------------------------------';

    public function testNoMarkersReturnsInputUnchangedWithoutQuerying(): void
    {
        $repo = $this->createMock(TaskLogRepository::class);
        // Fast path: a marker-free log must not hit the database at all.
        $repo->expects($this->never())->method('getFileLogsByIds');

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $log = "[INFO] start\n[INFO] finish";
        $this->assertSame($log, $stitcher->stitch($log));
    }

    public function testSingleMarkerIsReplacedWithHeaderAndPerFileText(): void
    {
        $repo = $this->createMock(TaskLogRepository::class);
        $repo->expects($this->atLeastOnce())->method('getFileLogsByIds')->with([7])->willReturn(
            Result::successWithArray([
                7 => ['file_path' => '/media/show.mkv', 'raw_output' => "[INFO] file line a\n[INFO] file line b"],
            ]),
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $log = implode("\n", ['[INFO] header', FileLogMarker::line(7), '[INFO] footer']);
        $expected = implode("\n", [
            '[INFO] header',
            '',
            self::DIVIDER,
            'File: /media/show.mkv',
            self::DIVIDER,
            '[INFO] file line a',
            '[INFO] file line b',
            '[INFO] footer',
        ]);

        $this->assertSame($expected, $stitcher->stitch($log));
    }

    public function testMultipleMarkersSplicedInOrder(): void
    {
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([
                1 => ['file_path' => '/a.mkv', 'raw_output' => 'one'],
                2 => ['file_path' => '/b.mkv', 'raw_output' => 'two'],
            ]),
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $log = implode("\n", [
            'head',
            FileLogMarker::line(1),
            'middle',
            FileLogMarker::line(2),
            'tail',
        ]);
        $expected = implode("\n", [
            'head',
            '',
            self::DIVIDER,
            'File: /a.mkv',
            self::DIVIDER,
            'one',
            'middle',
            '',
            self::DIVIDER,
            'File: /b.mkv',
            self::DIVIDER,
            'two',
            'tail',
        ]);

        $this->assertSame($expected, $stitcher->stitch($log));
    }

    public function testHeaderOmitsPathWhenNotRecorded(): void
    {
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([3 => ['file_path' => '', 'raw_output' => 'body']]),
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $out = $stitcher->stitch(implode("\n", ['head', FileLogMarker::line(3)]));

        $this->assertStringContainsString(self::DIVIDER . "\nFile\n" . self::DIVIDER, $out);
        $this->assertStringNotContainsString('File:', $out);
        $this->assertStringContainsString('body', $out);
    }

    public function testMissingIdRendersOnlyThePlaceholder(): void
    {
        $repo = self::createStub(TaskLogRepository::class);
        // Id 9 was pruned from tasks.db. Absent from the returned map.
        $repo->method('getFileLogsByIds')->willReturn(Result::successWithArray([]));

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $log = implode("\n", ['head', FileLogMarker::line(9), 'tail']);
        $expected = implode("\n", [
            'head',
            '',
            '(per-file log no longer available)',
            'tail',
        ]);

        $this->assertSame($expected, $stitcher->stitch($log));
    }

    public function testRepositoryFailureDegradesToPlaceholdersNoRawMarkerLeaks(): void
    {
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(Result::databaseFailure('boom'));

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $log = implode("\n", ['head', FileLogMarker::line(3), FileLogMarker::line(4), 'tail']);
        $out = $stitcher->stitch($log);

        $this->assertStringNotContainsString('@@FILE_LOG_REF', $out);
        $this->assertSame(
            implode("\n", [
                'head',
                '',
                '(per-file log no longer available)',
                '',
                '(per-file log no longer available)',
                'tail',
            ]),
            $out,
        );
    }


    /**
     * A per-file log that opens with the task's own banner names its file and its place in
     * the run, so a second header counting only the stored logs would contradict it.
     */
    public function testAPerFileLogWithItsOwnBannerGetsNoSecondHeader(): void
    {
        $banner = [
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=3] ' . self::DIVIDER,
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=4] File (4/4): /media/d.mkv',
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=5] ' . self::DIVIDER,
            '[INFO] 2026-10-08 10:00:01.000 -07:00: [job=7 pid=42 seq=6] Removed 1 subtitle track',
        ];
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([4 => ['file_path' => '/media/d.mkv', 'raw_output' => implode("\n", $banner)]]),
        );

        $out = (new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter()))
            ->stitch(implode("\n", ['head', FileLogMarker::line(4), 'tail']));

        $this->assertSame(implode("\n", ['head', '', ...$banner, 'tail']), $out);
    }

    /** A find task names a file with a plain `File: path` line, which counts as naming it. */
    public function testAFindTasksFileLineCountsAsNamingTheFile(): void
    {
        $line = '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=3] File: /media/e.mkv';
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([5 => ['file_path' => '/media/e.mkv', 'raw_output' => $line]]),
        );

        $out = (new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter()))
            ->stitch(implode("\n", ['head', FileLogMarker::line(5)]));

        $this->assertSame(implode("\n", ['head', '', $line]), $out);
    }

    /** A banner past the leading lines is some later file's, so this one still gets a header. */
    public function testABannerDeepInTheTextDoesNotNameTheFile(): void
    {
        $text = implode("\n", [
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=1] one',
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=2] two',
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=3] three',
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=4] four',
            '[INFO] 2026-10-08 10:00:00.000 -07:00: [job=7 pid=42 seq=5] File (2/2): /media/f.mkv',
        ]);
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([6 => ['file_path' => '/media/f.mkv', 'raw_output' => $text]]),
        );

        $out = (new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter()))
            ->stitch(FileLogMarker::line(6));

        $this->assertStringStartsWith("\n" . self::DIVIDER . "\nFile: /media/f.mkv\n", $out);
    }

    // Size cap. Stitching runs inside the web request, whose limit is 256M in
    // production, and peak is several times the stitched text.


    /**
 * A run whose per-file output exceeds the cap stops inlining and says so.
 * Before the cap, a full-library run_all built ~383 MB of text at ~740 MB
 * peak and simply exhausted the web process.
 */
    public function testOversizedLogIsTruncatedWithAnAccountingFooter(): void
    {
        // Each file carries 1 MB, so the 32 MB cap is crossed well before file 60.
        $payload = str_repeat('x', 1048576);
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturnCallback(
            static function (array $ids) use ($payload): Result {
                $map = [];
                foreach ($ids as $fileId) {
                    // getFileLogsByIds() is contracted to int[]; assert rather than
                    // cast, so a drift in that contract fails here loudly.
                    if (!is_int($fileId)) {
                        self::fail('getFileLogsByIds() must be called with int ids.');
                    }
                    $map[$fileId] = ['file_path' => '/media/' . $fileId . '.mkv', 'raw_output' => $payload];
                }
                return Result::successWithArray($map);
            },
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $lines = ['head'];
        for ($id = 1; $id <= 60; $id++) {
            $lines[] = FileLogMarker::line($id);
        }
        $out = $stitcher->stitch(implode("\n", $lines));

        $this->assertLessThan(40 * 1048576, strlen($out), 'the cap must bound the stitched size');

        // Never hand the 32 MB haystack to a string assertion. PHPUnit exports the
        // whole haystack into its failure message, so under mutation testing every
        // mutant this test KILLS writes 33 MB into Infection's JSON report. Nine of
        // them made it 299 MB and OOM'd the run after it had finished.
        // Assert on the bounded slices the claims actually live in, and on a plain
        // bool where the claim is about the whole text.
        $this->assertFalse(
            str_contains($out, '@@FILE_LOG_REF'),
            'a truncated log still never leaks a raw marker',
        );
        $footer = substr($out, -1024);
        $this->assertStringContainsString('Log truncated at 32 MB', $footer);
        $this->assertStringContainsString('Open an individual file', $footer);
        // The COUNT, not just the sentence. 'of 60 per-file log(s) not shown'
        // is satisfied by any number in front of it, so it held neither the
        // `break` that stops the walk at the cap (turn it into `continue` and
        // $truncatedAt runs on to 60, so the footer claims 1 file was omitted)
        // nor the `$total - $truncatedAt + 1` arithmetic that counts them.
        // 1 MB per file against a 32 MB cap: file 33 is the first that cannot
        // be inlined, leaving 60 - 33 + 1 = 28.
        $this->assertStringContainsString('28 of 60 per-file log(s) not shown', $footer);
        $this->assertStringContainsString('(from file 33 onward)', $footer);
        // The files before the cap are still fully inlined.
        $this->assertStringContainsString('File: /media/1.mkv', substr($out, 0, 1024));
    }

    /**
 * The cap must not disturb a log that fits. The common case has to stay
 * byte-identical, including its lack of a trailing newline.
 */
    public function testLogUnderTheCapIsUnaffectedByTruncation(): void
    {
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturn(
            Result::successWithArray([9 => ['file_path' => '/media/a.mkv', 'raw_output' => 'small']]),
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());
        $out = $stitcher->stitch(implode("\n", ['head', FileLogMarker::line(9), 'tail']));

        $this->assertStringNotContainsString('Log truncated', $out);
        $this->assertSame(
            implode("\n", ['head', '', self::DIVIDER, 'File: /media/a.mkv', self::DIVIDER, 'small', 'tail']),
            $out,
        );
    }

    /**
 * Per-file logs are fetched in chunks as the log is walked, not all up front.
 * A run with more files than one chunk must therefore issue more than one
 * read and still resolve every marker.
 */
    public function testPerFileLogsAreFetchedInChunksAcrossALongRun(): void
    {
        $fetchCalls = 0;
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturnCallback(
            static function (array $ids) use (&$fetchCalls): Result {
                $fetchCalls++;
                self::assertLessThanOrEqual(500, count($ids), 'each read must stay within one chunk');
                $map = [];
                foreach ($ids as $fileId) {
                    if (!is_int($fileId)) {
                        self::fail('getFileLogsByIds() must be called with int ids.');
                    }
                    $map[$fileId] = ['file_path' => '/media/' . $fileId . '.mkv', 'raw_output' => 'log ' . $fileId];
                }
                return Result::successWithArray($map);
            },
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $lines = [];
        for ($id = 1; $id <= 1200; $id++) {
            $lines[] = FileLogMarker::line($id);
        }
        $out = $stitcher->stitch(implode("\n", $lines));

        $this->assertGreaterThan(1, $fetchCalls, 'a 1200-file run must not be fetched in a single read');
        $this->assertStringContainsString('log 1' . "\n", $out);
        $this->assertStringContainsString('log 1200', $out);
        $this->assertStringContainsString('File: /media/1200.mkv', $out);
        $this->assertStringNotContainsString('(per-file log no longer available)', $out, 'chunking must not lose a file');
    }

    /**
     * A per-file log that is gone (its runtime.job_files row was pruned, so
     * getFileLogsByIds() simply does not return it) must cost exactly that one
     * file its text.
     *
     * The loop must not ask "is this id in the map?" to decide whether to load
     * the next chunk. A pruned row inside a chunk would read as not loaded yet:
     * the reload pulled the next chunk over the map, every remaining marker of
     * the current chunk then missed as well, and each of those misses drained
     * another chunk out of $pending until it was empty. Measured on this shape:
     * 351 of 600 files showed the placeholder, including all 100 of the second
     * chunk, which had been fetched successfully.
 */
    public function testOnePrunedPerFileLogCostsOnlyThatFile(): void
    {
        $prunedId = 250;
        $requested = [];
        $repo = self::createStub(TaskLogRepository::class);
        $repo->method('getFileLogsByIds')->willReturnCallback(
            static function (array $ids) use ($prunedId, &$requested): Result {
                $requested[] = $ids;
                $map = [];
                foreach ($ids as $fileId) {
                    if (!is_int($fileId)) {
                        self::fail('getFileLogsByIds() must be called with int ids.');
                    }
                    if ($fileId === $prunedId) {
                        continue; // the row no longer has raw_output
                    }
                    $map[$fileId] = ['file_path' => '/media/' . $fileId . '.mkv', 'raw_output' => 'log ' . $fileId];
                }
                return Result::successWithArray($map);
            },
        );

        $stitcher = new TaskLogStitcher($repo, self::createStub(ResultHandler::class), new ByteFormatter());

        $lines = [];
        for ($id = 1; $id <= 600; $id++) {
            $lines[] = FileLogMarker::line($id);
        }
        $lines[] = '[INFO] run finished'; // so every inlined block ends in a newline
        $out = $stitcher->stitch(implode("
", $lines));

        $this->assertSame(
            1,
            substr_count($out, '(per-file log no longer available)'),
            'exactly one file is missing, so exactly one placeholder',
        );
        foreach ([1, 249, 251, 500, 501, 600] as $stillThere) {
            $this->assertStringContainsString(
                "
log {$stillThere}
",
                $out,
                "file {$stillThere} was fetched and must still be inlined",
            );
        }
        // And the read pattern is unchanged: two chunks, in order, neither refetched.
        $this->assertSame([range(1, 500), range(501, 600)], $requested);
    }
}
