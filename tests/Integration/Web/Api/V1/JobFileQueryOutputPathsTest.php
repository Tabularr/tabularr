<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Tasks\User\Convert\Remux;
use App\Web\Api\V1\Queries\JobFileQuery;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The end event of a run maps only the paths its launch named to the versions the run wrote of
 * them, so {@see JobFileQuery::outputPaths()} reads the outputs of those paths and no others.
 *
 * A run over most of a large library writes hundreds of thousands of versions, and the end event
 * names none of them unless the launch named its file, so a read of every output held all of
 * them in the notification worker for nothing.
 */
final class JobFileQueryOutputPathsTest extends ControllerDatabaseTest
{
    use AssertsResults;

    /** How many other files the run wrote a version of, besides the one its launch named. */
    private const int OTHER_OUTPUTS = 3_000;

    public function testTheOutputsOfTheNamedPathsAreReadAndNoOthers(): void
    {
        $named = $this->libraryPath . '/Example/old.mkv';
        $this->seedRunWithOutputs(9, $named, self::OTHER_OUTPUTS);

        $read = self::assertSucceeded($this->service(JobFileQuery::class)->outputPaths(9, [$named, $this->libraryPath . '/Other']));

        self::assertSame([$named => $this->libraryPath . '/Example/episode.mkv'], $read, 'The read held the outputs of files the launch did not name.');
    }

    /** The rows read follow the paths the launch named, not the number of versions the run wrote. */
    public function testTheRowsReadDoNotGrowWithTheRunsOutputs(): void
    {
        $named = $this->libraryPath . '/Example/old.mkv';
        $this->seedRunWithOutputs(9, $named, 10);
        $this->seedRunWithOutputs(10, $named, self::OTHER_OUTPUTS);
        $query = $this->service(JobFileQuery::class);

        $small = self::assertSucceeded($query->outputPaths(9, [$named]));
        $large = self::assertSucceeded($query->outputPaths(10, [$named]));

        self::assertSame([1, 1], [count($small), count($large)], 'A run with more outputs read more rows for the same named path.');
    }

    public function testARunWhoseLaunchNamedNoFileReadsNothing(): void
    {
        $this->seedRunWithOutputs(9, $this->libraryPath . '/Example/old.mkv', 50);

        self::assertSame([], self::assertSucceeded($this->service(JobFileQuery::class)->outputPaths(9, [])));
    }

    /** A file split into several outputs maps to its first, as before. */
    public function testASplitMapsToItsFirstOutput(): void
    {
        $named = $this->libraryPath . '/Example/old.mkv';
        $this->seedRunWithOutputs(9, $named, 0);
        $this->insert('media_files', ['id' => 50, 'file_path' => $this->libraryPath . '/Example/part2.mkv', 'filename' => 'part2.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-09-01 00:00:00']);
        $this->db->exec('INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, new_media_file_id, status) VALUES (9, 2, ' . "'" . $named . "'" . ", 50, 'completed')");

        self::assertSame([$named => $this->libraryPath . '/Example/episode.mkv'], self::assertSucceeded($this->service(JobFileQuery::class)->outputPaths(9, [$named])));
    }

    /**
     * A run that wrote file 1 from the named file 2, and `$others` versions of other files, each
     * from a file whose row a purge removed, so its path is the job file's own.
     */
    private function seedRunWithOutputs(int $jobId, string $named, int $others): void
    {
        $this->insert('jobs', ['id' => $jobId, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'completed']);
        $this->db->exec('INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, new_media_file_id, status) VALUES (' . $jobId . ', 2, ' . "'" . $named . "'" . ", 1, 'completed')");
        if ($others === 0) {
            return;
        }
        $first = 1000 * $jobId;
        self::assertTrue($this->db->exec(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . $others . ')
             INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT ' . $first . " + i, '" . $this->libraryPath . "/Out/' || i || '.mkv', i || '.mkv', 'mkv', 1, 1, '2026-09-01 00:00:00' FROM n",
        ), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . $others . ')
             INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, new_media_file_id, status)
             SELECT ' . $jobId . ", 900000 + i, '" . $this->libraryPath . "/In/' || i || '.avi', " . $first . " + i, 'completed' FROM n",
        ), $this->db->lastErrorMsg());
    }
}
