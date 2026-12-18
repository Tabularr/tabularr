<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\References\ReferenceDirectory;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Http\Request;
use App\Web\PresetPreview\ShippedExtensionGroups;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\MediaTablePresetService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;

/** Pins preset request parsing and repository outcomes at the service boundary. */
final class MediaTablePresetServiceBehaviorTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, string, bool}> */
    public static function saves(): iterable
    {
        foreach (['Column', 'Filter', 'Style', 'Rename'] as $type) {
            foreach ([null, '17'] as $id) {
                foreach (['valid', 'malformed', 'blank'] as $input) {
                    foreach ([false, true] as $fails) {
                        yield $type . '-' . ($id ?? 'create') . '-' . $input . '-' . ($fails ? 'failure' : 'success')
                            => [$type, $id, $input, $fails];
                    }
                }
            }
        }
    }

    /** Saves preserve parsed values, distinguish creates from updates, and carry the write result. */
    #[DataProvider('saves')]
    public function testSaveParsesTheRequestAndReturnsTheWriteOutcome(string $type, ?string $id, string $input, bool $fails): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $payload = $type === 'Column' ? [['key' => 'title.title', 'pinned' => true]] : ['version' => 1];
        $raw = match ($input) {
            'valid' => json_encode($payload, JSON_THROW_ON_ERROR),
            'malformed' => 'not json',
            default => '',
        };
        $field = match ($type) {
            'Column' => 'columns_json',
            'Style' => 'config_json',
            default => 'rules_json',
        };
        $expected = $input === 'valid' ? $payload : ($type === 'Column' ? [['key' => 'file.filename']] : []);
        $saved = ['preset_id' => $id ?? '19', 'presets' => [$payload]];
        $returned = $fails ? Result::databaseFailure('Database is read only.')
            : Result::successWithArray($saved, 'Saved by repository.');
        $args = ['Name with spaces', $this->identicalTo($expected), $this->identicalTo($id)];
        if ($type === 'Rename') {
            $args[] = 'template';
            $args[] = '{title} 日本語';
        }
        if ($type === 'Filter') {
            $args[] = AdditionalFiles::WholeTitle;
        }
        // A save knows what a value can name here.
        if ($type === 'Filter' || $type === 'Style') {
            $args[] = $this->callback(static fn(mixed $choices): bool => $choices instanceof FilterValueChoices && $choices->libraryIds === ['movies' => 3]
                && isset((($choices->extensionGroups ?? static fn(): array => [])())['video']));
        }
        // A filter, style, or column list that cannot be read never reaches the save, which would store an empty one.
        $refused = $input === 'malformed' && $type !== 'Rename';
        $repository->expects($refused ? $this->never() : $this->once())->method('save' . $type . 'Preset')->with(...$args)->willReturn($returned);
        $service = $this->service($repository);
        $request = new Request('POST', '/presets', body: [
            'name' => '  Name with spaces  ',
            'preset_id' => $id === null ? '  ' : '  ' . $id . '  ',
            $field => ' ' . $raw . ' ',
            'columns' => ' file.filename , , ',
            'mode' => ' template ',
            'template' => '{title} 日本語',
            'additional_files' => ' title ',
        ]);
        $result = match ($type) {
            'Filter' => $service->saveFilterPreset($request),
            'Style' => $service->saveStylePreset($request),
            'Rename' => $service->saveRenamePreset($request),
            default => $service->saveColumnPreset($request),
        };

        if ($refused) {
            self::assertTrue($result->isInvalidArgumentFailure());
            return;
        }
        if ($type !== 'Column') {
            self::assertSame($returned, $result);
            return;
        }
        if ($fails) {
            self::assertSame([true, ReaderMessage::DATABASE_ERROR], [$result->isRuntimeFailure(), $result->getMessage()]);
            return;
        }
        self::assertSame(['Saved column preset "Name with spaces".', $saved], [$result->getMessage(), $result->isSuccess() ? $result->getValue() : null]);
    }

    /** The check answers what a builder may show, and reads no database. */
    public function testAnImportIsCheckedWithoutASave(): void
    {
        $service = $this->service(self::createStub(UiPresetRepository::class));
        $check = static fn(string $type, string $config): Result => $service->checkImportedPreset(new Request('POST', '/presets', body: ['type' => ' ' . $type . ' ', 'file' => '{"made_with":"dev","preset_type":"' . $type . '","name":" Name ","config":' . $config . '}']));

        $checked = $check('column', '[{"key":"file.filename","label":"File"}]');
        $config = [['key' => 'file.filename', 'label' => 'File', 'format' => 'auto', 'width' => 'auto', 'pinned' => false, 'wrap' => false, 'enabled' => true]];
        self::assertSame([
            'name' => 'Name', 'description' => '', 'config' => $config, 'notes' => [], 'made_with' => 'The preset was made with a development build of Tabularr.', 'source' => null,
            'kind' => 'column', 'maker' => 'a development build of Tabularr', 'fingerprint' => PresetSource::fingerprint($config),
            'words' => ['lead' => 'Shows 1 column:', 'lines' => [['text' => 'File Filename, named “File”', 'join' => '']]],
        ], $checked->isSuccess() ? $checked->getValue() : null);
        self::assertSame('The preset could not be read. Its text is not valid JSON.', $check('column', 'not json')->getMessage());
        self::assertSame('This file is not a Media Table preset.', $service->checkImportedPreset(new Request('POST', '/presets', body: ['file' => '{}']))->getMessage());
        self::assertSame('Rule 1: “file.nope” is not a field this version knows.', $check('filter', '{"rules":[{"source":"file","field":"nope","operator":"eq","values":["x"]}]}')->getMessage());
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function operations(): iterable
    {
        foreach (['Column', 'Filter', 'Style', 'Rename'] as $type) {
            $operations = match ($type) {
                'Rename' => ['delete'],
                'Style'  => ['delete', 'duplicate'],
                default  => ['delete', 'duplicate', 'export'],
            };
            foreach ($operations as $operation) {
                foreach ([false, true] as $fails) {
                    yield $operation . $type . ($fails ? '-failure' : '-success') => [$operation, $type, $fails];
                }
            }
        }
    }

    /** Deletes, duplicates, and exports preserve the repository result and trim the selected ID. */
    #[DataProvider('operations')]
    public function testOperationsTrimTheIdAndPreserveRepositoryResults(string $operation, string $type, bool $fails): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $result = $fails ? Result::databaseFailure('Write failed.') : Result::successWithArray([
            'preset_type' => strtolower($type), 'version' => 1, 'name' => 'Saved preset', 'config' => ['version' => 1],
        ]);
        $method = $operation === 'export' ? 'exportPreset' : $operation . $type . 'Preset';
        $args = $operation === 'export' ? [strtolower($type), '17'] : ['17'];
        $repository->expects($this->once())->method($method)->with(...$args)->willReturn($result);

        $answered = $this->service($repository)->{$operation . $type . 'Preset'}(' 17 ');
        self::assertInstanceOf(Result::class, $answered);
        self::assertSame([$result->isFailure(), $result->isSuccess() ? $result->getValue() : $result->getMessage()], [$answered->isFailure(), $answered->isSuccess() ? $answered->getValue() : $answered->getMessage()]);
    }

    /** A file that leaves the installation says the library by name, and a style need not be saved to be a file. */
    public function testAnExportedFileNamesItsLibraries(): void
    {
        $rule = ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['4']];
        $repository = self::createStub(UiPresetRepository::class);
        $repository->method('exportPreset')->willReturn(Result::successWithArray(PresetFile::of('filter', 'Mine', ['rules' => [$rule]])));
        $service = $this->service($repository, ReferenceDirectories::holding([RowReference::Library->value => [['id' => 4, 'key' => 'movies', 'name' => 'Movies']]]));

        $filter = $service->exportFilterPreset('17');
        self::assertTrue($filter->isSuccess(), $filter->getMessage());
        self::assertSame(['rules' => [array_replace($rule, ['values' => ['Movies'], 'by' => 'name'])]], $filter->getValue()['config']);

        $style = $service->exportStylePreset(new Request('POST', '/presets', body: ['name' => 'Draft', 'config_json' => (string) json_encode(['version' => 2, 'styles' => [['columns' => [['source' => 'file', 'field' => 'library_id']], 'operator' => 'eq', 'values' => ['4'], 'when' => [$rule]]]])]));
        self::assertTrue($style->isSuccess(), $style->getMessage());
        self::assertSame(['version', 'made_with', 'preset_type', 'name', 'config'], array_keys($style->getValue()));
        self::assertSame(['style', 'Draft'], [$style->getValue()['preset_type'], $style->getValue()['name']]);
        self::assertSame(2, substr_count((string) json_encode($style->getValue()), '"values":["Movies"]'));
        self::assertTrue($service->exportStylePreset(new Request('POST', '/presets', body: ['config_json' => 'no']))->isFailure());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hides(): iterable
    {
        foreach (['Column', 'Filter', 'Style'] as $type) {
            yield 'hide' . $type => [$type, true];
            yield 'show' . $type => [$type, false];
        }
    }

    /** Hiding trims the selected ID and passes the flag on, and a blank ID never reaches the repository. */
    #[DataProvider('hides')]
    public function testHidingTrimsTheIdAndPassesTheFlag(string $type, bool $hidden): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $result = Result::successWithArray(['presets' => []]);
        $repository->expects($this->once())->method('set' . $type . 'PresetHidden')->with('17', $hidden)->willReturn($result);
        $service = $this->service($repository);

        self::assertSame($result, $service->{'set' . $type . 'PresetHidden'}(' 17 ', $hidden));
        $blank = $service->{'set' . $type . 'PresetHidden'}('  ', $hidden);
        self::assertInstanceOf(Result::class, $blank);
        self::assertSame('Missing preset_id.', $blank->getMessage());
    }

    /** @return iterable<string, array{non-empty-string}> */
    public static function blankIds(): iterable
    {
        foreach (['deleteFilterPreset', 'deleteStylePreset', 'deleteRenamePreset', 'exportFilterPreset'] as $method) {
            yield $method => [$method];
        }
    }

    /** @param non-empty-string $method */
    #[DataProvider('blankIds')]
    public function testBlankIdsReturnAnArgumentFailureBeforeCallingTheRepository(string $method): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $repository->expects($this->never())->method($method === 'exportFilterPreset' ? 'exportPreset' : $method);

        $service = $this->service($repository);
        $result = match ($method) {
            'deleteFilterPreset' => $service->deleteFilterPreset('  '),
            'deleteStylePreset' => $service->deleteStylePreset('  '),
            'deleteRenamePreset' => $service->deleteRenamePreset('  '),
            default => $service->exportFilterPreset('  '),
        };
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** Builds the final style adapter over the same repository double. */
    /** A rename save ignores the unsupported edits field and passes only rules and template. */
    public function testRenameSaveIgnoresTheEditField(): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $edits = ['items' => [['anchor' => 'end', 'offset' => 0, 'remove' => 9, 'insert' => '']], 'include_extension' => true];
        $returned = Result::successWithArray(['presets' => []], 'Saved by repository.');
        $repository->expects($this->once())->method('saveRenamePreset')
            ->with('Drop reaction', [], null, 'current_name', '')
            ->willReturn($returned);
        $request = new Request('POST', '/presets', body: [
            'name' => 'Drop reaction',
            'rules_json' => '{}',
            'mode' => 'current_name',
            'edits_json' => json_encode($edits, JSON_THROW_ON_ERROR),
        ]);

        self::assertSame($returned, $this->service($repository)->saveRenamePreset($request));
    }

    /** Invalid data in the unsupported edits field does not affect a preset save. */
    public function testRenameSaveIgnoresAnInvalidEditField(): void
    {
        $repository = $this->createMock(UiPresetRepository::class);
        $returned = Result::successWithArray(['presets' => []], 'Saved by repository.');
        $repository->expects($this->once())->method('saveRenamePreset')
            ->with('Bad', [], null, 'current_name', '')->willReturn($returned);
        $request = new Request('POST', '/presets', body: [
            'name' => 'Bad',
            'mode' => 'current_name',
            'edits_json' => '{"items": [{"anchor": "start", "offset": 0, "remove": 0, "insert": "a/b"}], "include_extension": false}',
        ]);

        $result = $this->service($repository)->saveRenamePreset($request);
        self::assertSame($returned, $result);
    }

    private function service(UiPresetRepository $repository, ?ReferenceDirectory $references = null): MediaTablePresetService
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaTablePresetService(
            $repository,
            new StylePresetRepository($repository, $cache, $handler),
            new PresetTemplateRepository(self::createStub(Config::class), $logger),
            new PresetFileReader(new PresetShapes(), null),
            $references ?? ReferenceDirectories::holding([]),
            new FilterValueChoicesReader(new ShippedExtensionGroups(), self::createConfiguredStub(LibraryRepository::class, ['listLibraries' => Result::successWithArray([['id' => 3, 'name' => 'Movies']]), 'listLibrariesWithPaths' => Result::successWithArray([['id' => 3, 'name' => 'Movies', 'paths' => [['id' => 7, 'path' => '/media/Movies']]]])]), $handler),
            self::createStub(\App\Web\Services\PresetSources::class),
            new \App\Web\Services\TemplateCopyFollow($repository, new PresetTemplateRepository(self::createStub(Config::class), $logger), $handler),
            $handler,
            $logger,
            \Tests\Support\Config\FixedLibraryRegistry::withMusic(),
        );
    }
}
