<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Web\Controllers\MediaTreeController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\TreeRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaTableService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Web\ControllerDatabaseTest;

/** Pins the tree view's folder rows, disk placeholders, filters and failed reads. */
final class MediaTreeControllerDatabaseTest extends ControllerDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->replaceService(UnreachableRootGuard::class, ProbeGuardFactory::probesEverything());
    }

    public function testLibraryExpansionListsItsFolders(): void
    {
        $folders = array_values(array_filter($this->rows($this->libraryPath), static fn(array $row): bool => $row['kind'] === 'folder'));

        self::assertSame($this->libraryPath . '/Example', $folders[0]['attrs']['path'] ?? null);
        self::assertSame(2, $folders[0]['attrs']['depth'] ?? null);
    }

    /**
     * A folder's files follow the header's sort, not the order they were added in.
     *
     * @param array<string, string> $query
     */
    #[DataProvider('sortedFiles')]
    public function testAFoldersFilesFollowTheRequestedSort(array $query, string $first, string $second): void
    {
        $this->seedFile(4, 1, $this->libraryPath . '/Example/a-first.mkv');
        $this->seedFile(5, 1, $this->libraryPath . '/Example/b-second.mkv');
        $this->db->exec("UPDATE media_files SET library_id = 1, created_at = CASE id WHEN 4 THEN '2026-10-01 00:00:00' ELSE '2026-10-02 00:00:00' END WHERE id IN (4, 5)");

        $paths = $this->filePaths($this->rows($this->libraryPath . '/Example', $query));

        self::assertLessThan(
            array_search($this->libraryPath . '/Example/' . $second, $paths, true),
            array_search($this->libraryPath . '/Example/' . $first, $paths, true),
            implode("\n", $paths),
        );
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function sortedFiles(): array
    {
        return [
            'file name ascending' => [['sort' => 'filename', 'dir' => 'asc'], 'a-first.mkv', 'b-second.mkv'],
            'file name descending' => [['sort' => 'filename', 'dir' => 'desc'], 'b-second.mkv', 'a-first.mkv'],
            'no sort, newest first' => [[], 'b-second.mkv', 'a-first.mkv'],
        ];
    }

    #[DataProvider('requestedFiles')]
    public function testFilePathsExpandTheirParentAndHideDeletedFiles(string $filename): void
    {
        $rows = $this->rows($this->libraryPath . '/Example/' . $filename);
        $paths = $this->filePaths($rows);

        self::assertContains($this->libraryPath . '/Example/episode.mkv', $paths);
        self::assertNotContains($this->libraryPath . '/Example/old.mkv', $paths);
        foreach ($rows as $row) {
            self::assertSame($this->libraryPath . '/Example', $row['attrs']['parent_path'] ?? null);
            self::assertSame(2, $row['attrs']['depth'] ?? null);
        }
    }

    /** @return list<array{string}> */
    public static function requestedFiles(): array
    {
        return [['episode.mkv'], ['missing.mkv']];
    }

    /**
     * A missing folder whose name carries a dot reads as a file on disk, so only the index
     * tells it apart. Its files sit one level down, which an exact directory match misses.
     */
    public function testAMissingIndexedFolderWithADotExpandsItself(): void
    {
        $this->seedFile(4, 1, $this->libraryPath . '/Show.Name (2026)/Season 01/episode one.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1');

        $rows = $this->rows($this->libraryPath . '/Show.Name (2026)');

        self::assertSame(
            [[$this->libraryPath . '/Show.Name (2026)/Season 01', $this->libraryPath . '/Show.Name (2026)']],
            array_map(static fn(array $row): array => [$row['attrs']['path'] ?? null, $row['attrs']['parent_path'] ?? null], $rows),
        );
    }

    public function testAnUnindexedDirectoryListsDiskPlaceholders(): void
    {
        mkdir($this->libraryPath . '/Unindexed.2026');
        file_put_contents($this->libraryPath . '/Unindexed.2026/new.mkv', 'x');

        $rows = $this->rows($this->libraryPath . '/Unindexed.2026', ['depth' => '-1']);

        self::assertCount(1, $rows);
        self::assertSame('placeholder:' . $this->libraryPath . '/Unindexed.2026/new.mkv', $rows[0]['id']);
        self::assertTrue($rows[0]['attrs']['placeholder'] ?? null);
        self::assertSame(1, $rows[0]['attrs']['depth'] ?? null);
    }

    public function testAFilteredEmptyDirectorySaysNoFilesMatch(): void
    {
        mkdir($this->libraryPath . '/Empty');
        $filters = self::createStub(MediaFilterRuleResolver::class);
        $filters->method('resolveFilterRulesWithErrorsFromContext')->willReturn([
            'rules' => [['column' => 'file.filename', 'operator' => 'equals', 'value' => 'absent.mkv']], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => [],
        ]);
        $this->replaceService(MediaFilterRuleResolver::class, $filters);

        $rows = $this->rows($this->libraryPath . '/Empty');

        self::assertCount(1, $rows);
        self::assertSame('message', $rows[0]['kind']);
        self::assertSame($this->libraryPath . '/Empty', $rows[0]['attrs']['parent_path'] ?? null);
        self::assertStringContainsString('No files match', $rows[0]['cells'][0] ?? '');
    }

    public function testAnInvalidFilterAnswersItsErrors(): void
    {
        $filters = self::createStub(MediaFilterRuleResolver::class);
        $filters->method('resolveFilterRulesWithErrorsFromContext')->willReturn(['rules' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => [], 'errors' => ['Bad <filter> & retry']]);
        $this->replaceService(MediaFilterRuleResolver::class, $filters);

        $this->assertJsonResponse(
            $this->service(MediaTreeController::class)->treeRows($this->request($this->libraryPath)),
            422,
            ['ok' => false, 'error' => 'Filter could not be applied. Bad <filter> & retry'],
        );
    }

    #[DataProvider('failedReads')]
    public function testAFailedReadAnswersAnError(string $method, string $message): void
    {
        if ($method === 'fetchSubfolders') {
            $repo = self::createStub(TreeRepository::class);
            $repo->method($method)->willReturn(Result::databaseFailure('Read failed'));
            $this->replaceService(TreeRepository::class, $repo);
        } else {
            $service = self::createStub(MediaTableService::class);
            if ($method !== 'resolveContextForRequest') {
                $service->method('resolveContextForRequest')->willReturn(Result::successWithArray(['visible_column_keys' => ['file.filename']]));
            }
            $service->method($method)->willReturn(Result::databaseFailure('Read failed'));
            $this->replaceService(MediaTableService::class, $service);
        }

        $this->assertJsonResponse(
            $this->service(MediaTreeController::class)->treeRows($this->request($this->libraryPath)),
            500,
            ['ok' => false, 'error' => $message],
        );
    }

    /** @return list<array{string, string}> */
    public static function failedReads(): array
    {
        return [['resolveContextForRequest', 'Failed to resolve context.'], ['fetchSubfolders', 'Failed to load folder contents.'], ['fetchDirectChildren', 'Failed to load folder contents.']];
    }

    /**
     * The rows the tree lists for a folder, from a successful answer.
     *
     * @param array<string, string> $query
     * @return list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>
     */
    private function rows(string $path, array $query = []): array
    {
        $response = $this->service(MediaTreeController::class)->treeRows($this->request($path, $query));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->decode($response)['data']['rows'];
    }

    /**
     * @param list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}> $rows
     * @return list<string>
     */
    private function filePaths(array $rows): array
    {
        $paths = [];
        foreach ($rows as $row) {
            if ($row['kind'] === 'file') {
                $paths[] = Cast::toString($row['attrs']['file_path'] ?? '');
            }
        }

        return $paths;
    }

    /** @return array{data: array{rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>}} */
    private function decode(Response $response): array
    {
        /** @var array{data: array{rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>}} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /** @param array<string, mixed> $extra */
    private function request(string $path, array $extra = []): Request
    {
        return new Request('GET', '/', $extra + ['path' => $path, 'library_id' => '1', 'column_preset_id' => 'fixture']);
    }
}
