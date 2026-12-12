<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Tasks\User\Convert\Remux;
use App\Web\Api\V1\Controllers\SystemController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `GET /api/v1/system/summary` counts the library, the queue, the newest finished run, the
 * recent problems and the staged outputs from a real database, keeps the library totals until
 * a file changes, and matches its schema in `api/openapi.yaml`.
 */
final class SystemSummaryEndpointTest extends ControllerDatabaseTest
{
    public function testAQuietInstallCountsItsLibraryAndNothingElse(): void
    {
        $data = $this->summary();

        self::assertSame(['libraries' => 1, 'titles' => 1, 'titlesByKind' => ['movie' => 0, 'series' => 1, 'album' => 0], 'files' => 2, 'bytes' => 2048], $data['library']);
        self::assertSame(['running' => 0, 'queued' => 0, 'failedUnreviewed' => 0, 'lastFinished' => null], $data['tasks']);
        self::assertSame(['running' => false, 'percent' => null], $data['scan']);
        self::assertSame(['files' => 0, 'bytes' => 0], $data['staged']);
        self::assertSame([0, 0], [$this->value($data, 'events.errors'), $this->value($data, 'events.warnings')]);
    }

    /**
     * A new install without a password holds one reminder and no problem, so the summary says
     * what the top bar says: the status is ok, no issue needs attention, and one reminder is listed.
     */
    public function testAReminderIsCountedApartFromTheIssues(): void
    {
        self::assertSame(['status' => 'ok', 'issues' => 0, 'reminders' => 1, 'notChecked' => 0], $this->summary()['health']);
    }

    public function testTheQueueTheNewestRunAndARunningScanAreCounted(): void
    {
        $remux = TaskKeys::of(Remux::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $remux, 'status' => 'queued']);
        $this->insert('jobs', ['id' => 2, 'task_key' => $remux, 'status' => 'running']);
        $this->insert('jobs', ['id' => 3, 'task_key' => TaskKeys::scan('scan'), 'status' => 'running', 'percent' => 42]);
        $this->insert('jobs', ['id' => 4, 'task_key' => TaskKeys::scan('scan'), 'status' => 'queued', 'percent' => 0]);
        $this->insert('jobs', ['id' => 5, 'task_key' => $remux, 'status' => 'failed', 'finished_at' => '2026-11-12 09:00:00']);
        // Queued earlier, finished last, so the order is by when a run ended.
        $this->insert('jobs', ['id' => 6, 'task_key' => $remux, 'status' => 'completed_with_errors', 'finished_at' => '2026-11-12 10:00:00', 'result_changed' => 4, 'result_failed' => 1]);
        $this->insert('jobs', ['id' => 7, 'task_key' => $remux, 'status' => 'completed', 'finished_at' => '2026-11-12 08:00:00', 'reviewed_at' => null]);
        $this->insert('jobs', ['id' => 8, 'task_key' => $remux, 'status' => 'failed', 'finished_at' => '2026-11-11 08:00:00', 'reviewed_at' => '2026-11-11 09:00:00']);

        $data = $this->summary();

        self::assertSame(2, $this->value($data, 'tasks.running'));
        self::assertSame(2, $this->value($data, 'tasks.queued'));
        self::assertSame(2, $this->value($data, 'tasks.failedUnreviewed'));
        self::assertSame([
            'id' => 6, 'taskKey' => $remux, 'taskName' => 'Remux', 'status' => 'completed_with_errors',
            'finishedAt' => '2026-11-12T10:00:00Z', 'counts' => ['changed' => 4, 'failed' => 1],
        ], $this->value($data, 'tasks.lastFinished'));
        self::assertSame(['running' => true, 'percent' => 42], $data['scan']);
    }

    public function testRecentProblemsAndStagedFilesAreCounted(): void
    {
        $recent = gmdate('Y-m-d H:i:s', time() - 3600) . '.000';
        $old = gmdate('Y-m-d H:i:s', time() - 2 * 86400) . '.000';
        $this->event('error', $recent);
        $this->event('warning', $recent);
        $this->event('warning', $recent);
        $this->event('info', $recent);
        $this->event('error', $old);
        $this->insert('jobs', ['id' => 9, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'completed', 'finished_at' => '2026-11-12 10:00:00']);
        $this->insert('staged_outputs', [
            'job_id' => 9, 'task_key' => TaskKeys::of(Remux::class), 'media_file_id' => 1, 'source_path' => $this->libraryPath . '/Example/episode.mkv',
            'source_size' => 1024, 'source_mtime' => 1, 'outputs_json' => '[]', 'bytes' => 5000, 'staged_at' => '2026-11-12 10:00:00',
        ]);

        $data = $this->summary();

        self::assertSame([1, 2], [$this->value($data, 'events.errors'), $this->value($data, 'events.warnings')]);
        self::assertSame(['files' => 1, 'bytes' => 5000], $data['staged']);
    }

    public function testTheLibraryTotalsAreKeptUntilAFileChanges(): void
    {
        self::assertSame(2, $this->value($this->summary(), 'library.files'));

        // A stored row whose stamp still matches is served as it is.
        $this->db->exec('UPDATE cache_library_totals SET files = 99');
        self::assertSame(99, $this->value($this->summary(), 'library.files'));

        // A new file raises the stamp, so the totals are counted again.
        $this->insert('media_files', [
            'id' => 4, 'media_item_id' => 10, 'library_id' => 1, 'file_path' => $this->libraryPath . '/Example/new.mkv', 'filename' => 'new.mkv',
            'file_extension' => 'mkv', 'file_size' => 500, 'file_mtime' => 1, 'created_at' => '2026-11-12 00:00:00',
        ]);
        self::assertSame([3, 2548], [$this->value($this->summary(), 'library.files'), $this->value($this->summary(), 'library.bytes')]);

        // A removed file raises its library's generation.
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-12 01:00:00' WHERE id = 4");
        self::assertSame(2, $this->value($this->summary(), 'library.files'));
    }

    public function testATitleWithNoFileChangeIsStillCounted(): void
    {
        self::assertSame(1, $this->value($this->summary(), 'library.titles'));

        // A title outlives its files, so a purge or an import can change the titles alone.
        $this->insert('media_titles', ['id' => 2, 'kind' => 'movie', 'title' => 'Other', 'title_path' => $this->libraryPath . '/Other', 'created_at' => '2026-11-12 00:00:00', 'updated_at' => '2026-11-12 00:00:00']);
        $data = $this->summary();
        self::assertSame([2, 1], [$this->value($data, 'library.titles'), $this->value($data, 'library.titlesByKind.movie')]);

        $this->db->exec('DELETE FROM media_titles WHERE id = 2');
        self::assertSame(1, $this->value($this->summary(), 'library.titles'));
    }

    public function testAnUnknownParameterIsRefused(): void
    {
        $response = $this->service(SystemController::class)->summary(new Request('GET', '/api/v1/system/summary', ['fields' => 'library']));

        self::assertSame(400, $response->getStatusCode());
        OpenApiResponseValidator::assertMatches($response, '/system/summary', 'GET');
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $response = $this->service(SystemController::class)->summary(new Request('GET', '/api/v1/system/summary'));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        OpenApiResponseValidator::assertMatches($response, '/system/summary', 'GET');

        return $this->data($response);
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        $data = $this->responseValue($response, 'data');
        self::assertIsArray($data);

        /** @var array<string, mixed> */
        return $data;
    }

    /** @param array<string, mixed> $data */
    private function value(array $data, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    private function event(string $level, string $lastAt): void
    {
        $this->insert('runtime.events', [
            'created_at' => $lastAt, 'last_at' => $lastAt, 'level' => $level, 'kind' => 'app.error', 'message' => 'Something happened.',
            'source_tag' => 'web', 'pid' => 1, 'match_key' => uniqid('', true),
        ]);
    }
}
