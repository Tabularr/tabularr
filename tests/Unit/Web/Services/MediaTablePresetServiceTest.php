<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\MediaTablePresetService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class MediaTablePresetServiceTest extends TestCase
{
    /** The repository the service under test talks to, so a test can capture what it is handed. */
    private UiPresetRepository&MockObject $uiPresetRepository;

    private function makeService(): MediaTablePresetService
    {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $this->uiPresetRepository = $this->createMock(UiPresetRepository::class);

        // StylePresetRepository / PresetTemplateRepository are `final` and cannot be mocked;
        // build real instances from mockable leaf deps. The guard-clause paths tested here
        // return before any repository is touched, so the concrete instances are never called.
        $stylePresetRepository = new StylePresetRepository(
            self::createStub(UiPresetRepository::class),
            new VersionedCache(self::createStub(CacheVersionRepository::class), $logger, new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written')),
            $resultHandler,
        );
        $presetTemplateRepository = new PresetTemplateRepository(self::createStub(Config::class), $logger);

        return new MediaTablePresetService(
            $this->uiPresetRepository,
            $stylePresetRepository,
            $presetTemplateRepository,
            new PresetFileReader(new PresetShapes(), null),
            \Tests\Support\References\ReferenceDirectories::holding([]),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([['id' => 3, 'name' => 'Movies']]), 'listLibrariesWithPaths' => Result::successWithArray([['id' => 3, 'name' => 'Movies', 'paths' => [['id' => 7, 'path' => '/media/Movies']]]])]), $resultHandler),
            self::createStub(\App\Web\Services\PresetSources::class),
            new \App\Web\Services\TemplateCopyFollow($this->uiPresetRepository, new PresetTemplateRepository(self::createStub(Config::class), $logger), $resultHandler),
            $resultHandler,
            $logger,
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
    }

    /**
     * Runs saveColumnPreset() against a POST body and returns the `$columns` argument the
     * service handed the repository.
     *
     * The repository is mocked here deliberately: the question is what this service PASSES,
     * which is the seam the two input shapes meet at. What the repository then does with it
     * is UiPresetRepositoryTest's job, against a real SQLite database.
     *
     * The return type is what the callback can actually observe: willReturnCallback() hands
     * the closure a plain `array`, so claiming a key type here would be an assertion this
     * helper has not made. Each test pins the exact shape with assertSame instead.
     *
     * @param array<string, string> $body
     * @return array<mixed>
     */
    private function capturedColumns(array $body): array
    {
        $service = $this->makeService();

        $captured = null;
        $this->uiPresetRepository
            ->expects($this->once())
            ->method('saveColumnPreset')
            ->willReturnCallback(
                function (string $name, array $columns, ?string $presetId) use (&$captured): Result {
                    $captured = $columns;

                    return Result::successWithArray(['presets' => []]);
                },
            );

        $result = $service->saveColumnPreset(new Request('POST', '/media/presets/columns', body: $body));
        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertIsArray($captured, 'The repository was never called.');

        return $captured;
    }

    /**
     * The `columns` input is a bare comma-separated key list, and reaches the repository in
     * the ['key' => …] shape saveColumnPreset() declares. Not as a list of strings behind an
     * inline `@var` claiming otherwise.
     *
     * normalizePresetColumns() does have an is_string() branch that accepted the string form,
     * so this was never broken at runtime; it was just declared nowhere, and the annotation
     * was the only reason phpstan stayed quiet about the mismatch.
     */
    public function testTheCommaSeparatedColumnsInputReachesTheRepositoryInTheDeclaredShape(): void
    {
        $columns = $this->capturedColumns(['name' => 'P', 'columns' => 'file.filename,title.title']);

        self::assertSame([['key' => 'file.filename'], ['key' => 'title.title']], $columns);
    }

    /** Blank entries and padding in that list are dropped rather than saved as empty keys. */
    public function testTheCommaSeparatedColumnsInputIsTrimmedAndCompacted(): void
    {
        $columns = $this->capturedColumns(['name' => 'P', 'columns' => ' file.filename , , title.title ,']);

        self::assertSame([['key' => 'file.filename'], ['key' => 'title.title']], $columns);
    }

    /** columns_json is the shape the real builder posts, and passes through untouched. */
    public function testColumnsJsonIsPreferredOverTheCommaSeparatedList(): void
    {
        $columns = $this->capturedColumns([
            'name'         => 'P',
            'columns'      => 'ignored.key',
            'columns_json' => '[{"key":"file.filename","pinned":true}]',
        ]);

        self::assertSame([['key' => 'file.filename', 'pinned' => true]], $columns);
    }

    /**
     * A columns_json that cannot be read never reaches the save, as a filter's or a style's
     * cannot, because the save would then store the comma-separated list or nothing in place of
     * the columns the builder sent.
     */
    public function testUndecodableColumnsJsonIsRefusedWithoutASave(): void
    {
        $service = $this->makeService();
        $this->uiPresetRepository->expects($this->never())->method('saveColumnPreset');

        foreach (['not json at all', '"a text"', '12'] as $json) {
            $result = $service->saveColumnPreset(new Request('POST', '/media/presets/columns', body: [
                'name'         => 'P',
                'columns'      => 'file.filename',
                'columns_json' => $json,
            ]));

            self::assertTrue($result->isInvalidArgumentFailure(), $json);
            self::assertSame('The columns could not be read.', $result->getMessage(), $json);
        }
    }

    public function testDuplicateColumnPresetRejectsEmptyId(): void
    {
        $result = $this->makeService()->duplicateColumnPreset('');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testDeleteColumnPresetRejectsWhitespaceOnlyId(): void
    {
        $result = $this->makeService()->deleteColumnPreset('   ');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testDuplicateFilterPresetRejectsEmptyId(): void
    {
        $result = $this->makeService()->duplicateFilterPreset('');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testExportColumnPresetRejectsEmptyId(): void
    {
        $result = $this->makeService()->exportColumnPreset('');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    public function testDuplicateStylePresetRejectsEmptyId(): void
    {
        $result = $this->makeService()->duplicateStylePreset('');
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }
}
