<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\NameMark;
use App\Web\Controllers\MediaTableController;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Folder view's outline places every folder where its pages put it: one row per folder, in the
 * order of the pages, each with the files that follow its row. Collapse All builds every
 * folder's hidden run from it, so a folder it placed one row off would hide another folder's files.
 */
final class MediaFolderOutlineDatabaseTest extends ControllerDatabaseTest
{
    /** Folders below the fixture's library and how many files each holds, two of them one name in other capitals. */
    private const array FOLDERS = [
        'Alpha' => 3,
        'alpha' => 2,
        'Beta/Disc 1' => 250,
        'Beta/Disc 2' => 1,
        'Gamma' => 7,
        "Odd ' & % _ [name]" => 4,
        'Zed (2020)' => 201,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->replaceService(UnreachableRootGuard::class, ProbeGuardFactory::probesEverything());
        $id = 1000;
        foreach (self::FOLDERS as $folder => $count) {
            for ($i = 0; $i < $count; $i++) {
                $this->db->exec(sprintf(
                    "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, 1, '%s', '%s', 'mkv', %d, 1, '2026-10-01 00:00:00')",
                    $id,
                    \SQLite3::escapeString($this->libraryPath . '/' . $folder . '/f' . $i . '.mkv'),
                    'f' . $i . '.mkv',
                    ($id * 7919) % 1000 + 1,
                ));
                $id++;
            }
        }
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function orders(): iterable
    {
        yield 'by folder name' => [[], false];
        yield 'by folder name, files by size' => [['sort' => 'file.file_size', 'dir' => 'desc'], false];
        yield 'by the total size of each folder' => [['folder_sort' => 'file.file_size', 'folder_dir' => 'desc'], false];
        yield 'filtered' => [[], true];
        yield 'searched' => [['q' => 'f1'], false];
        yield 'searched and sorted by folder size' => [['q' => 'f2', 'folder_sort' => 'file.file_size', 'folder_dir' => 'asc'], false];
    }

    /** @param array<string, string> $query */
    #[DataProvider('orders')]
    public function testEveryFolderSitsWhereThePagesPutItWithTheFilesAfterIt(array $query, bool $filtered): void
    {
        $outline = $this->service(MediaTableRepository::class)->folderOutline($this->state($query, $filtered));
        self::assertTrue($outline->isSuccess(), $outline->getMessage());

        $placed = [];
        $position = 0;
        foreach ($outline->getValue() as $folder) {
            $placed[$position] = [$folder['label'], $folder['count']];
            $position += 1 + $folder['count'];
        }

        self::assertSame($this->foldersInThePages($query, $filtered, $position), $placed);
        self::assertGreaterThanOrEqual(5, count($placed));
    }

    public function testTheEndpointAnswersEachFolderAsItsPathAndFileCount(): void
    {
        $response = $this->service(MediaTableController::class)->folderOutline($this->request([]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        /** @var array{data: array{sort_pending: bool, folders: list<array{string, int}>}} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertFalse($body['data']['sort_pending']);
        self::assertContains([$this->libraryPath . '/Beta/Disc 1', 250], $body['data']['folders']);
        self::assertContains([$this->libraryPath . '/alpha', 2], $body['data']['folders']);
    }

    public function testASearchedFolderViewListsTheFoldersOfItsMatches(): void
    {
        $response = $this->service(MediaTableController::class)->folderOutline($this->request(['q' => 'f10']));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        /** @var array{data: array{folders: list<array{string, int}>}} $body */
        $body = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertContains([$this->libraryPath . '/Beta/Disc 1', 11], $body['data']['folders']);
        self::assertNotContains($this->libraryPath . '/Alpha', array_column($body['data']['folders'], 0));
    }

    public function testOnlyFolderViewListsItsFolders(): void
    {
        foreach ([['view' => 'flat'], ['view' => 'tree']] as $query) {
            $this->assertJsonResponse(
                $this->service(MediaTableController::class)->folderOutline($this->request($query)),
                422,
                ['ok' => false, 'error' => NameMark::fromStars('Only *Folder View* lists its folders.')],
            );
        }
    }

    /**
     * Every folder of every page the repository answers, by its place, with its file count.
     *
     * @param array<string, string> $query
     * @return array<int, array{string, int}>
     */
    private function foldersInThePages(array $query, bool $filtered, int $expectedRows): array
    {
        $folders = [];
        $position = 0;
        for ($page = 1; ; $page++) {
            $result = $this->service(MediaTableRepository::class)->fetchRows($this->state($query + ['page' => (string) $page], $filtered));
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $value = $result->getValue();
            self::assertSame($expectedRows, $value['total_rows']);
            $plan = $value['folder_plan'] ?? [];
            foreach ($plan as $entry) {
                if ($entry['kind'] === 'folder') {
                    $folders[$position] = [$entry['group_label'] ?? '', $entry['file_count'] ?? -1];
                    $position++;
                    continue;
                }
                $position += $entry['count'] ?? 0;
            }
            if ($plan === [] || $position >= $value['total_rows']) {
                return $folders;
            }
        }
    }

    /** @param array<string, string> $query */
    private function state(array $query, bool $filtered): MediaQueryState
    {
        $state = MediaQueryState::fromRequest($this->request($query));
        if ($filtered) {
            $state->filterRules = [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['1'], 'enabled' => true]];
        }

        return $state;
    }

    /** @param array<string, string> $query */
    private function request(array $query): Request
    {
        return new Request('GET', '/', $query + ['view' => 'folder', 'library_ids' => '1', 'path' => $this->libraryPath, 'column_preset_id' => 'fixture', 'sort' => 'filename', 'dir' => 'asc']);
    }
}
