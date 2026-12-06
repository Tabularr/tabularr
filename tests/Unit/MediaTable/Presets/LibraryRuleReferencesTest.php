<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Database\Migration\PresetShapes;
use App\Core\RowReference;
use App\Library\References\ReferenceIndex;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;

/** A rule on the library leaves an installation with the library's name, and lands on that library or refuses its preset. */
final class LibraryRuleReferencesTest extends TestCase
{
    /** A field whose values are ids of something else needs a name of its own in a file. */
    public function testEveryFieldThatMapsIdsIsCovered(): void
    {
        $lookups = [];
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            if (($meta['value_type'] ?? '') === 'id_map') {
                $lookups[$key] = $meta['lookup_type'] ?? '';
            }
        }

        // A title tag's value is its stable key, which every installation that has the tag shares.
        self::assertSame([
            'file.library_id' => LibraryRuleReferences::LOOKUP,
            'file.library_folder' => LibraryRuleReferences::FOLDER_LOOKUP,
            'title.title_tags' => 'title_tags',
        ], $lookups);
        self::assertTrue(LibraryRuleReferences::isLibraryField('file', 'library_id'));
        self::assertFalse(LibraryRuleReferences::isLibraryField('file', 'library_folder'));
        self::assertFalse(LibraryRuleReferences::isLibraryField('title', 'title_tags'));
        self::assertSame(
            [RowReference::Library, RowReference::LibraryFolder, null],
            [LibraryRuleReferences::referenceOf('file', 'library_id'), LibraryRuleReferences::referenceOf('file', 'library_folder'), LibraryRuleReferences::referenceOf('title', 'title_tags')],
        );
    }

    /**
     * A Library Folder condition leaves an installation as its folders' paths, in a settings file, a
     * preset file, and a share to the presets website, and lands on the folders of those paths here,
     * whatever their ids, as a Library condition lands on its libraries.
     */
    public function testALibraryFolderConditionTravelsByItsFoldersPaths(): void
    {
        $config = ['rules' => [$this->folderRule(['11', '12'])], 'additional_files' => 'matching'];

        foreach ([true, false] as $byName) {
            $file = LibraryRuleReferences::exportConfig('filter', $config, $this->foldersThere(), $byName);
            self::assertSame([['/media/Anime', 'D:/Movies'], 'name'], [$this->part($file, 'rules', 0)['values'], $this->part($file, 'rules', 0)['by']]);

            $read = LibraryRuleReferences::readConfig('filter', $file, $this->foldersHere(), !$byName);

            self::assertNull($read['problem']);
            self::assertEquals(['40', '41'], $this->part($read['config'], 'rules', 0)['values']);
            self::assertArrayNotHasKey('by', $this->part($read['config'], 'rules', 0));
        }
    }

    /** A folder no library here has fails its preset, and a removed folder travels as one already gone. */
    public function testALibraryFolderConditionThatNamesAFolderThatIsNotHereIsRefused(): void
    {
        $file = LibraryRuleReferences::exportConfig('filter', ['rules' => [$this->folderRule(['11', '13'])]], $this->foldersThere(), true);
        self::assertSame(
            'Rule 1 names the library folder “/media/Kids”, which is not here.',
            LibraryRuleReferences::readConfig('filter', $file, $this->foldersHere())['problem'],
        );

        $gone = LibraryRuleReferences::exportConfig('filter', ['rules' => [$this->folderRule(['77'])]], $this->foldersThere(), true);
        self::assertSame(
            'Rule 1 names a library folder that was already gone where the file was written.',
            LibraryRuleReferences::readConfig('filter', $gone, $this->foldersHere())['problem'],
        );
        self::assertSame(
            'Rule 1 names a library folder by a number that means something only on the installation that wrote the file.',
            LibraryRuleReferences::readConfig('filter', ['rules' => [$this->folderRule(['11'])]], $this->foldersHere())['problem'],
        );
    }

    /** The presets website has no folders, so it keeps the paths, as it keeps the names of libraries. */
    public function testTheWebsiteKeepsAFoldersPath(): void
    {
        $site = new PresetFileReader(new PresetShapes(), null);
        $json = (string) json_encode(PresetFile::of('filter', 'Mine', ['rules' => [$this->folderRule(['/media/Anime']) + ['by' => 'name']], 'additional_files' => 'matching'], '0.1.0'));

        $read = $site->read($json);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([['/media/Anime'], 'name'], [$this->part($read->getValue()->config, 'rules', 0)['values'], $this->part($read->getValue()->config, 'rules', 0)['by']]);
    }

    public function testAFilterLandsOnTheSameLibraryUnderAnotherId(): void
    {
        $config = ['rules' => [$this->rule(['1', '2']), ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['1']]], 'additional_files' => 'matching'];

        foreach ([true, false] as $byName) {
            $file = LibraryRuleReferences::exportConfig('filter', $config, $this->there(), $byName);
            self::assertSame(['Movies', 'TV'], $this->part($file, 'rules', 0)['values']);
            self::assertSame(!$byName, isset($this->part($file, 'rules', 0)['keys']));
            self::assertSame(['1'], $this->part($file, 'rules', 1)['values'], 'A number on another field is text.');

            $read = LibraryRuleReferences::readConfig('filter', $file, $this->here(), !$byName);

            self::assertNull($read['problem']);
            self::assertEquals(['2', '1'], $this->part($read['config'], 'rules', 0)['values']);
            self::assertArrayNotHasKey('by', $this->part($read['config'], 'rules', 0));
            self::assertArrayNotHasKey('keys', $this->part($read['config'], 'rules', 0));
        }
    }

    /** A rule holds a name where a person typed one, which the filter reads too. */
    public function testATypedNameTravelsAsTheLibraryItNames(): void
    {
        $file = $this->part(['rules' => LibraryRuleReferences::exportRules([$this->rule(['movies', 'Nowhere'])], $this->there(), false)], 'rules', 0);

        self::assertSame([['Movies', 'Nowhere'], ['movies', '']], [$file['values'], $file['keys']]);
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function storedValues(): iterable
    {
        yield 'a picked library' => [' 12 ', 12];
        foreach (['1.5', '1e3', '-4', '+4', '0x1', '1984 Films', '', '１２'] as $name) {
            yield 'the name "' . $name . '"' => [$name, null];
        }
    }

    #[DataProvider('storedValues')]
    public function testOnlyDigitsAloneAreAnId(string $value, ?int $id): void
    {
        self::assertSame($id, LibraryRuleReferences::id($value));
    }

    /** A library may be named with a number that is no id, which an export reads as the name it is. */
    public function testANameWithANumberTravelsAsAName(): void
    {
        $file = $this->part(['rules' => LibraryRuleReferences::exportRules([$this->rule(['1.5', '2e0'])], $this->there(), true)], 'rules', 0);

        self::assertSame(['1.5', '2e0'], $file['values']);
    }

    public function testAFilterThatNamesALibraryThatIsNotHereIsRefused(): void
    {
        foreach (['eq', 'neq'] as $operator) {
            $file = LibraryRuleReferences::exportConfig('filter', ['rules' => [['operator' => $operator] + $this->rule(['1', '3'])]], $this->there(), false);
            $read = LibraryRuleReferences::readConfig('filter', $file, $this->here(), true);

            self::assertSame('Rule 1 names the library “Anime”, which is not here.', $read['problem']);
        }
        $gone = LibraryRuleReferences::exportConfig('filter', ['rules' => [$this->rule(['77'])]], $this->there(), false);
        self::assertSame('Rule 1 names a library that was already gone where the file was written.', LibraryRuleReferences::readConfig('filter', $gone, $this->here(), true)['problem']);
    }

    /** A value without its mark is a row id of another installation, and a key is read in a settings file alone. */
    public function testARowIdIsNeverUsed(): void
    {
        $byNumber = 'Rule 1 names a library by a number that means something only on the installation that wrote the file.';
        foreach ([true, false] as $keyed) {
            self::assertSame($byNumber, LibraryRuleReferences::readConfig('filter', ['rules' => [$this->rule(['1'])]], $this->here(), $keyed)['problem']);
            self::assertSame($byNumber, LibraryRuleReferences::readConfig('filter', ['rules' => [['values' => 1] + $this->rule([])]], $this->here(), $keyed)['problem']);
        }
        self::assertSame(
            'Rule 1 names its libraries in a way that cannot be read.',
            LibraryRuleReferences::readConfig('filter', ['rules' => [$this->rule(['Movies']) + ['by' => 'name']]], $this->here(), true)['problem'],
        );
        self::assertSame(
            'Rule 1 names the library “2”, which is not here.',
            LibraryRuleReferences::readConfig('filter', ['rules' => [$this->rule(['2']) + ['by' => 'name']]], $this->here())['problem'],
            'A number is a name once the file says so.',
        );
    }

    /** A style on the library and one whose Only When asks for it are left out alone, and each is named. */
    public function testAStyleThatNamesALibraryThatIsNotHereIsLeftOut(): void
    {
        $config = ['version' => 2, 'styles' => [
            $this->style('a', [['source' => 'file', 'field' => 'library_id']], ['1']),
            $this->style('b', [['source' => 'file', 'field' => 'library_id']], ['3']),
            $this->style('c', [['source' => 'file', 'field' => 'filename']], ['x'], [$this->rule(['3'])]),
            $this->style('d', [['source' => 'file', 'field' => 'filename']], ['x'], [$this->rule(['2'])]),
        ]];
        $file = LibraryRuleReferences::exportConfig('style', $config, $this->there(), false);

        $read = LibraryRuleReferences::readConfig('style', $file, $this->here(), true);

        self::assertSame(['a', 'd'], array_column(is_array($read['config']['styles']) ? $read['config']['styles'] : [], 'id'));
        self::assertSame(['2'], $this->part($read['config'], 'styles', 0)['values']);
        self::assertSame([
            'Style 2 names the library “Anime”, which is not here. The style was left out.',
            'Style 3, Only When: Rule 1 names the library “Anime”, which is not here. The style was left out.',
        ], array_map(static fn($note): string => $note->sentence(), $read['notes']));

        $none = LibraryRuleReferences::readConfig('style', ['styles' => [$this->style('a', [['source' => 'file', 'field' => 'library_id']], ['1'])]], $this->here(), true);
        self::assertStringStartsWith('No style of this preset can be used. Style 1 names a library by a number', (string) $none['problem']);
    }

    /** Its values are library ids on one of its columns and text on the other. */
    public function testAStyleOnTheLibraryAndAnotherColumnLeavesAsTwo(): void
    {
        $style = $this->style('a', [['source' => 'file', 'field' => 'library_id'], ['source' => 'file', 'field' => 'folder_name']], ['1']);
        $file = LibraryRuleReferences::exportConfig('style', ['styles' => [$style]], $this->there(), true);

        self::assertSame([['1'], 'folder_name'], [$this->part($file, 'styles', 0)['values'], $this->column($file, 0)]);
        self::assertSame([['Movies'], 'library_id', 'name'], [$this->part($file, 'styles', 1)['values'], $this->column($file, 1), $this->part($file, 'styles', 1)['by']]);
    }

    /** A stranger's file says a name and nothing else of the library. */
    public function testAnExportedFileHoldsTheNameAloneAndImportsWholeWhereItIsKnown(): void
    {
        $config = LibraryRuleReferences::exportConfig('filter', ['rules' => [$this->rule(['1'])], 'additional_files' => 'matching'], $this->there(), true);
        $json = (string) json_encode(PresetFile::of('filter', 'Mine', $config, '0.1.0'));

        self::assertStringContainsString('"values":["Movies"]', $json);
        self::assertStringNotContainsString('keys', $json);
        $here = new PresetFileReader(new PresetShapes(), ReferenceDirectories::holding([RowReference::Library->value => [['id' => 8, 'key' => 'cinema', 'name' => 'movies']]]));
        $read = $here->read($json, 'filter');
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['8'], $this->part($read->getValue()->config, 'rules', 0)['values']);

        $elsewhere = new PresetFileReader(new PresetShapes(), ReferenceDirectories::holding([]));
        self::assertSame('Rule 1 names the library “Movies”, which is not here.', $elsewhere->read($json)->getMessage());
    }

    /** The preset website has no libraries. It keeps the names, refuses a row id, and takes no key. */
    public function testTheWebsiteKeepsTheNamesAndRefusesARowId(): void
    {
        $site = new PresetFileReader(new PresetShapes(), null);
        $file = static fn(array $rule): string => (string) json_encode(PresetFile::of('filter', 'Mine', ['rules' => [$rule], 'additional_files' => 'matching'], '0.1.0'));

        $named = $site->read($file($this->rule(['Movies']) + ['by' => 'name']));
        self::assertTrue($named->isSuccess(), $named->getMessage());
        self::assertSame([['Movies'], 'name'], [$this->part($named->getValue()->config, 'rules', 0)['values'], $this->part($named->getValue()->config, 'rules', 0)['by']]);
        self::assertStringStartsWith('Rule 1 names a library by a number', $site->read($file($this->rule(['1'])))->getMessage());
        self::assertSame('Rule 1: “keys” is not a part of a rule this version knows.', $site->read($file($this->rule(['Movies']) + ['by' => 'name', 'keys' => ['movies']]))->getMessage());
        self::assertStringContainsString('already gone', $site->read($file($this->rule(['']) + ['by' => 'name']))->getMessage());

        $style = $this->style('a', [['source' => 'file', 'field' => 'library_id']], ['Movies']) + ['by' => 'name'];
        $kept = $site->read((string) json_encode(PresetFile::of('style', 'Mine', ['version' => 2, 'styles' => [$style]], '0.1.0')));
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertSame(['name', []], [$this->part($kept->getValue()->config, 'styles', 0)['by'], $kept->getValue()->notes]);
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private function part(array $config, string $list, int $position): array
    {
        $parts = $config[$list] ?? null;
        $part = is_array($parts) ? $parts[$position] ?? null : null;
        self::assertIsArray($part);

        return $part;
    }

    /** @param array<array-key, mixed> $config */
    private function column(array $config, int $style): mixed
    {
        $columns = $this->part($config, 'styles', $style)['columns'];

        return is_array($columns) && is_array($columns[0] ?? null) ? $columns[0]['field'] : null;
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private function rule(array $values): array
    {
        return ['id' => 'r', 'source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => $values, 'enabled' => true, 'connector' => 'and'];
    }

    /**
     * @param list<array{source: string, field: string}> $columns
     * @param list<string> $values
     * @param list<array<string, mixed>> $when
     * @return array<string, mixed>
     */
    private function style(string $id, array $columns, array $values, array $when = []): array
    {
        return ['id' => $id, 'enabled' => true, 'columns' => $columns, 'operator' => 'eq', 'values' => $values, 'when' => $when, 'decoration' => ['borderColor' => 'style-red']];
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private function folderRule(array $values): array
    {
        return ['field' => 'library_folder'] + $this->rule($values);
    }

    private function foldersThere(): ReferenceIndex
    {
        return ReferenceDirectories::index([RowReference::LibraryFolder->value => [
            ['id' => 11, 'key' => '', 'name' => '/media/Anime'],
            ['id' => 12, 'key' => '', 'name' => 'D:/Movies'],
            ['id' => 13, 'key' => '', 'name' => '/media/Kids'],
        ]]);
    }

    /** The same folders under other ids, one of them spelled in other capitals, and no Kids folder. */
    private function foldersHere(): ReferenceIndex
    {
        return ReferenceDirectories::index([RowReference::LibraryFolder->value => [
            ['id' => 40, 'key' => '', 'name' => '/media/Anime'],
            ['id' => 41, 'key' => '', 'name' => 'd:/movies'],
        ]]);
    }

    private function there(): ReferenceIndex
    {
        return ReferenceDirectories::libraries([1 => ['movies', 'Movies'], 2 => ['tv', 'TV'], 3 => ['anime', 'Anime']]);
    }

    private function here(): ReferenceIndex
    {
        return ReferenceDirectories::libraries([1 => ['tv', 'TV'], 2 => ['movies', 'Movies'], 3 => ['kids', 'Kids']]);
    }
}
