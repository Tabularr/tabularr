<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Web\Controllers\MediaTreeController;
use App\Web\Http\Request;
use App\Web\Presenters\MediaGridRows;
use App\Web\Repositories\TreeRepository;
use App\Web\Services\FileIconService;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\ProbeGuardFactory;

final class MediaTreeControllerTest extends TestCase
{
    use \Tests\Support\Config\BuildsWebSettings;

    private MediaTreeController $controller;

    /** @var Stub&LibraryRepository */
    private LibraryRepository $libraryRepository;

    /** @var Stub&MediaTableService */
    private MediaTableService $mediaTableService;

    /** @var Stub&TreeRepository */
    private TreeRepository $treeRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject&MediaGridRows */
    private MediaGridRows $gridRows;

    protected function setUp(): void
    {
        $mediaTableService = self::createStub(MediaTableService::class);
        $this->mediaTableService = $mediaTableService;
        $this->treeRepository = self::createStub(TreeRepository::class);
        $this->gridRows = $this->createMock(MediaGridRows::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $mediaFilterRuleResolver = self::createStub(MediaFilterRuleResolver::class);
        $mediaFilterRuleResolver->method('resolveFilterRulesWithErrorsFromContext')
            ->willReturn(['rules' => [], 'errors' => [], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []]);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        // MediaTreeService is final. Build a real one over mocked collaborators.
        $mediaTreeService = new MediaTreeService(
            $mediaTableService,
            $this->libraryRepository,
            self::createStub(\App\Library\Paths\TitlePathResolver::class),
            $this->webSettings(),
            $resultHandler,
            $logger,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $this->controller = new MediaTreeController(
            $mediaTableService,
            $this->treeRepository,
            $mediaFilterRuleResolver,
            $this->libraryRepository,
            $mediaTreeService,
            self::createStub(FileIconService::class),
            $resultHandler,
            $logger,
            ProbeGuardFactory::probesEverything(),
            self::createStub(Config::class),
            $this->gridRows,
            new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()),
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function mockRequest(array $query): Request
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')
            ->willReturnCallback(static fn(string $k, string $d = ''): string => $query[$k] ?? $d);
        $request->method('getIntQuery')
            ->willReturnCallback(static fn(string $k, int $d = 0): int => isset($query[$k]) ? (int) $query[$k] : $d);
        return $request;
    }

    public function testPathOutsideLibraryReturns403(): void
    {
        // A request the tree cannot answer builds no row.
        $this->gridRows->expects(self::never())->method('treeRows');

        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray(['/media/allowed']));

        $response = $this->controller->treeRows($this->mockRequest(['path' => '/somewhere/else']));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * A share on another computer that no library names is refused before the disk is
     * asked, so a page that names one cannot make the server open a connection to it.
     */
    public function testAShareOutsideEveryLibraryIsNeverAsked(): void
    {
        $this->gridRows->expects(self::never())->method('treeRows');
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray(['/media/allowed']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $logger = self::createStub(LoggerInterface::class);
        $controller = new MediaTreeController(
            $this->mediaTableService,
            $this->treeRepository,
            self::createStub(MediaFilterRuleResolver::class),
            $this->libraryRepository,
            new MediaTreeService(
                $this->mediaTableService,
                $this->libraryRepository,
                self::createStub(\App\Library\Paths\TitlePathResolver::class),
                $this->webSettings(),
                new ResultHandler($logger),
                $logger,
                ProbeGuardFactory::silentShare('//attacker/share', $disk),
            ),
            self::createStub(FileIconService::class),
            new ResultHandler($logger),
            $logger,
            ProbeGuardFactory::silentShare('//attacker/share', $disk),
            self::createStub(Config::class),
            $this->gridRows,
            new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()),
        );

        $response = $controller->treeRows($this->mockRequest(['path' => '//attacker/share/x.mkv']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $disk->asked);
    }

    public function testTreeRowsRefuseAnUnnamedFolder(): void
    {
        // A request the tree cannot answer builds no row.
        $this->gridRows->expects(self::never())->method('treeRows');

        $response = $this->controller->treeRows($this->mockRequest(['path' => '']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($this->jsonBody($response)['ok']);
    }

    public function testTreeRowsRefuseAFolderOutsideEveryLibrary(): void
    {
        // A request the tree cannot answer builds no row.
        $this->gridRows->expects(self::never())->method('treeRows');

        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray(['/media/allowed']));

        $response = $this->controller->treeRows($this->mockRequest(['path' => '/somewhere/else']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse($this->jsonBody($response)['ok']);
    }

    public function testTreeRowsListTheSubfoldersThenTheFilesAtTheChildDepth(): void
    {
        $this->libraryRepository->method('listPathStrings')
            ->willReturn(Result::successWithArray(['/media/tv']));
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([]));
        $this->mediaTableService->method('resolveContextForRequest')->willReturn(Result::successWithArray([
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [],
            'column_metadata' => [],
        ]));
        $folder = ['type' => 'folder', 'item_name' => 'Season 01', 'full_path' => '/media/tv/Show/Season 01', 'depth' => 3, 'parent_path' => '/media/tv/Show'];
        $this->treeRepository->method('fetchSubfolders')->willReturn(Result::successWithArray([$folder]));
        $this->mediaTableService->method('fetchDirectChildren')->willReturn(Result::successWithArray([
            'rows' => [['id' => 7, 'file_path' => '/media/tv/Show/extra.mkv', 'filename' => 'extra.mkv']],
            'visible_column_keys' => ['file.filename'],
            'visible_column_configs' => [],
        ]));
        $this->gridRows->method('columns')->willReturn(['keys' => ['file.filename'], 'metadata' => [], 'configs' => []]);
        $this->gridRows->expects(self::once())->method('treeRows')
            ->with(self::callback(static fn(array $rows): bool => self::isTheListing($rows, $folder)))
            ->willReturn([['id' => '/media/tv/Show/Season 01', 'kind' => 'folder', 'attrs' => [], 'cells' => ['']]]);

        $response = $this->controller->treeRows($this->mockRequest(['path' => '/media/tv/Show', 'depth' => '3']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true, 'data' => [
            'column_keys' => ['file.filename'],
            'rows' => [['id' => '/media/tv/Show/Season 01', 'kind' => 'folder', 'attrs' => [], 'cells' => ['']]],
        ]], $this->jsonBody($response));
    }

    /**
     * Whether the rows a listing hands on are the subfolder, then the file at the child depth.
     *
     * @param array<array-key, mixed> $rows
     * @param array<string, mixed>    $folder
     */
    private static function isTheListing(array $rows, array $folder): bool
    {
        $file = $rows[1] ?? null;

        return count($rows) === 2 && $rows[0] === $folder && is_array($file)
            && ($file['type'] ?? null) === 'file' && ($file['depth'] ?? null) === 3
            && ($file['parent_path'] ?? null) === '/media/tv/Show';
    }

    /** @return array<string, mixed> */
    private function jsonBody(\App\Web\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** A folder whose path is not UTF-8 is listed by the id its row carries. */
    public function testTreeRowsListTheFolderAnEncodedIdNames(): void
    {
        $asked = null;
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray(['/media/tv']));
        $this->libraryRepository->method('listLibraries')->willReturn(Result::successWithArray([]));
        $this->mediaTableService->method('resolveContextForRequest')->willReturn(Result::successWithArray(['visible_column_keys' => [], 'visible_column_configs' => [], 'column_metadata' => []]));
        $this->treeRepository->method('fetchSubfolders')->willReturnCallback(static function (string $path) use (&$asked): Result {
            $asked = $path;

            return Result::successWithArray([]);
        });
        $this->mediaTableService->method('fetchDirectChildren')->willReturn(Result::successWithArray(['rows' => [], 'visible_column_keys' => [], 'visible_column_configs' => []]));
        $this->gridRows->method('columns')->willReturn(['keys' => [], 'metadata' => [], 'configs' => []]);
        $this->gridRows->expects(self::once())->method('treeRows')->willReturn([]);

        $listed = $this->controller->treeRows($this->mockRequest(['path' => 'bytes:' . rawurlencode("/media/tv/Show \xE9")]));
        $outside = $this->controller->treeRows($this->mockRequest(['path' => 'bytes:' . rawurlencode("/etc/\xE9")]));

        $this->assertSame(200, $listed->getStatusCode());
        $this->assertSame("/media/tv/Show \xE9", $asked);
        $this->assertSame(403, $outside->getStatusCode());
    }
}
