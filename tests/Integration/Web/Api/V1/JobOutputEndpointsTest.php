<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api\V1;

use App\Tasks\Logging\FileLogMarker;
use App\Tasks\User\Convert\Remux;
use App\Web\Api\V1\Controllers\JobOutputController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * A job's files and its saved log answer from `runtime.db` through the real controller, in
 * the run's order and a page at a time, and every answer matches its schema in
 * `api/openapi.yaml`.
 */
final class JobOutputEndpointsTest extends ControllerDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'completed']);
        $this->insert('runtime.job_files', [
            'id' => 1, 'job_id' => 7, 'media_file_id' => 1, 'new_media_file_id' => 3, 'status' => 'evaluated', 'effect' => 'changed',
            'resolved_at' => '2026-10-01 10:00:00', 'report_json' => '{"v":1,"summary":"Removed 2 tracks","details":[]}', 'raw_output' => 'file one output',
        ]);
        $this->insert('runtime.job_files', [
            'id' => 2, 'job_id' => 7, 'media_file_id' => 0, 'file_path' => '/elsewhere/unindexed.mkv', 'status' => 'failed', 'report_json' => 'not json',
        ]);
        $this->insert('runtime.job_file_reasons', ['job_id' => 7, 'reason_id' => 1, 'summary' => 'Could not open the file']);
        $this->insert('runtime.job_listed_files', ['job_id' => 7, 'seq' => 1, 'media_file_id' => 1, 'state' => 2, 'job_file_id' => 1]);
        $this->insert('runtime.job_listed_files', ['job_id' => 7, 'seq' => 2, 'media_file_id' => 0, 'state' => 5, 'reason_id' => 1, 'job_file_id' => 2]);
        $this->insert('runtime.job_listed_files', ['job_id' => 7, 'seq' => 3, 'media_file_id' => 3, 'state' => 0]);
        $this->insert('runtime.job_logs', ['job_id' => 7, 'raw_output' => "line one\n" . FileLogMarker::line(1) . "\nline three"]);
    }

    public function testAJobsFilesAnswerInTheRunsOrder(): void
    {
        $response = $this->call('files', 7);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            [1, 'changed', 1, 3, $this->libraryPath . '/Example/episode.mkv', 'Removed 2 tracks', '2026-10-01T10:00:00Z', true],
            [2, 'failed', null, null, '/elsewhere/unindexed.mkv', 'Could not open the file', null, false],
            [3, 'queued', 3, null, $this->libraryPath . '/Example/unscanned.mkv', null, null, false],
        ], array_map(static fn(mixed $row): array => is_array($row) ? array_values($row) : [], $this->list($response)));
    }

    public function testAJobsFilesFilterByStateAndPageByCursor(): void
    {
        self::assertSame([2], array_column($this->list($this->call('files', 7, ['state' => 'failed'])), 'position'));
        self::assertSame(400, $this->call('files', 7, ['state' => 'done'])->getStatusCode());

        $first = $this->call('files', 7, ['limit' => '2']);
        $cursor = $this->responseValue($first, 'page.nextCursor');
        self::assertIsString($cursor);
        self::assertSame([3], array_column($this->list($this->call('files', 7, ['limit' => '2', 'cursor' => $cursor])), 'position'));
    }

    public function testTheLogHasEachFilesOutputInPlace(): void
    {
        $lines = [];
        $cursor = null;
        do {
            $response = $this->call('log', 7, ['limit' => '2'] + ($cursor === null ? [] : ['cursor' => $cursor]));
            $lines = [...$lines, ...$this->list($response)];
            $cursor = $this->responseValue($response, 'page.nextCursor');
            self::assertTrue($cursor === null || is_string($cursor));
        } while ($cursor !== null && count($lines) < 50);

        $texts = array_column($lines, 'text');
        self::assertSame(range(1, count($lines)), array_column($lines, 'line'));
        self::assertSame('line one', $texts[0]);
        self::assertSame('line three', $texts[count($texts) - 1]);
        self::assertContains('file one output', $texts);
    }

    public function testAJobThatDoesNotExistIsNotFound(): void
    {
        self::assertSame(404, $this->call('files', 99)->getStatusCode());
        self::assertSame(404, $this->call('log', 99)->getStatusCode());
    }

    /** @param array<string, string> $query */
    private function call(string $action, int $jobId, array $query = []): Response
    {
        $request = new Request('GET', '/api/v1/jobs/' . $jobId . '/' . $action, $query, [], [], ['id' => (string) $jobId]);
        $controller = $this->service(JobOutputController::class);
        $response = $action === 'files' ? $controller->files($request) : $controller->log($request);
        OpenApiResponseValidator::assertMatches($response, '/jobs/{id}/' . $action, 'GET');

        return $response;
    }

    /** @return list<array<mixed>> */
    private function list(Response $response): array
    {
        $rows = $this->responseValue($response, 'data');
        self::assertIsArray($rows);

        return array_values(array_filter($rows, is_array(...)));
    }
}
