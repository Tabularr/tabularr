<?php

declare(strict_types=1);

namespace Tests\Unit\Library\References;

use App\Core\RowReference;
use App\Library\References\PortableReference;
use App\Library\References\ReferenceIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;

/** What a file says for a row id, and which row that is on the installation that reads the file. */
final class ReferenceIndexTest extends TestCase
{
    public function testASettingsFileNamesARowByItsKeyAndAFileOnItsOwnByItsName(): void
    {
        $index = $this->here();

        self::assertSame(['key' => 'movies', 'name' => 'Movies'], $index->describe(RowReference::Library, 4)->toArray());
        self::assertSame(['name' => 'Movies'], $index->describeByName(RowReference::Library, 4)->toArray());
        self::assertSame(['key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr'], $index->describe(RowReference::Connection, 1)->toArray());
        self::assertSame(['name' => 'Sonarr', 'type' => 'sonarr'], $index->describeByName(RowReference::Connection, 1)->toArray());
        self::assertSame([], $index->describe(RowReference::Library, 99)->toArray(), 'A removed row is named as nothing.');
    }

    /** @param array<string, string|bool> $entry */
    #[DataProvider('references')]
    public function testAReferenceNamesOneRowOrNone(RowReference $kind, array $entry, int $id, string $problem): void
    {
        $match = $this->here()->find(PortableReference::fromFile($kind, $entry));

        self::assertSame([$id, $problem], [$match->id, $match->problem]);
        self::assertSame($id > 0, $match->isFound());
    }

    /** @return iterable<string, array{RowReference, array<string, string|bool>, int, string}> */
    public static function references(): iterable
    {
        yield 'a key' => [RowReference::Library, ['key' => 'movies', 'name' => 'Movies'], 4, ''];
        yield 'a key whose library was renamed' => [RowReference::Library, ['key' => 'movies', 'name' => 'Films'], 4, ''];
        yield 'a key that is not here, though the name is' => [RowReference::Library, ['key' => 'films', 'name' => 'Movies'], 0, 'the library “Movies”, which is not here'];
        yield 'a key and a name of two libraries' => [RowReference::Library, ['key' => 'movies', 'name' => 'TV'], 0, 'the library “TV”, whose ID “movies” belongs to “Movies” here'];
        yield 'an exact name' => [RowReference::Library, ['name' => 'TV'], 5, ''];
        yield 'a name that differs in letter case' => [RowReference::Library, ['name' => 'movies'], 4, ''];
        yield 'an exact name beside one that differs in letter case' => [RowReference::Library, ['name' => 'Kids'], 6, ''];
        yield 'a letter case two libraries differ from' => [RowReference::Library, ['name' => 'KIDS'], 0, 'the library “KIDS”, and two here have that name'];
        yield 'a name that is not here' => [RowReference::Library, ['name' => 'Anime'], 0, 'the library “Anime”, which is not here'];
        yield 'a number' => [RowReference::Library, ['name' => '4'], 0, 'the library “4”, which is not here'];
        yield 'a library that was gone' => [RowReference::Library, [], 0, 'a library that was already gone where the file was written'];
        yield 'a connection' => [RowReference::Connection, ['key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr'], 1, ''];
        yield 'a connection of another type' => [RowReference::Connection, ['key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'radarr'], 0, 'the connection “Sonarr”, which is not here'];
        yield 'a name two connections have' => [RowReference::Connection, ['name' => 'Plex', 'type' => 'plex'], 0, 'the connection “Plex”, and two here have that name'];
        yield 'a rename preset' => [RowReference::RenamePreset, ['name' => 'By season'], 8, ''];
        yield 'a name two rename presets have' => [RowReference::RenamePreset, ['name' => 'Twice'], 0, 'the rename preset “Twice”, and two here have that name'];
        yield 'a name two had where the file was written' => [RowReference::RenamePreset, ['name' => 'By season', 'shared' => true], 0, 'the rename preset “By season”, and two had that name where the file was written'];
        yield 'a record' => [RowReference::Record, ['name' => '7'], 0, 'a record, which only the installation that wrote the file has'];
    }

    /** A name two rename presets have names neither, and the file says so. */
    public function testANameTwoRowsHaveIsMarked(): void
    {
        self::assertSame(['name' => 'Twice', 'shared' => true], $this->here()->describe(RowReference::RenamePreset, 9)->toArray());
        self::assertSame(['name' => 'Plex', 'type' => 'plex', 'shared' => true], $this->here()->describeByName(RowReference::Connection, 2)->toArray());
        self::assertSame(['key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex'], $this->here()->describe(RowReference::Connection, 2)->toArray(), 'Its key still names one.');
    }

    public function testARowAnImportLeftOutIsNotTheOneOfItsNameHere(): void
    {
        $index = $this->here()->withLeftOut(RowReference::RenamePreset, ['BY SEASON']);

        $match = $index->find(new PortableReference(RowReference::RenamePreset, '', 'By season'));
        self::assertSame([0, 'the rename preset “By season”, which was left out'], [$match->id, $match->problem]);
        self::assertSame(4, $index->find(new PortableReference(RowReference::Library, '', 'Movies'))->id);
    }

    public function testAPageShowsANameForEveryId(): void
    {
        self::assertSame([4 => 'Movies', 5 => 'TV', 6 => 'Kids', 7 => 'kids'], $this->here()->names(RowReference::Library));
        self::assertSame(['TV', 'Removed Library', 'Removed Rename Preset'], [
            $this->here()->label(RowReference::Library, 5),
            $this->here()->label(RowReference::Library, 99),
            $this->here()->label(RowReference::RenamePreset, 99),
        ]);
    }

    /** A name is cut to the longest an import reads, and the cut can end at a space or a joiner that the next reading would take. */
    public function testAReferenceReadFromItsOwnFileIsTheSame(): void
    {
        foreach ([str_repeat('a', 499) . ' b', str_repeat('a', 499) . "\u{200D}b", str_repeat('a', 498) . " \u{200D}b"] as $name) {
            $read = PortableReference::fromFile(RowReference::Library, ['name' => $name]);

            self::assertSame($read->toArray(), PortableReference::fromFile(RowReference::Library, $read->toArray())->toArray());
        }
    }

    public function testAnEntryThatIsNoEntryMatchesNothing(): void
    {
        foreach (['4', 4, null, [], ['key' => ['movies']]] as $entry) {
            self::assertFalse($this->here()->find(PortableReference::fromFile(RowReference::Library, $entry))->isFound());
        }
    }

    private function here(): ReferenceIndex
    {
        return ReferenceDirectories::index([
            RowReference::Library->value => [
                ['id' => 4, 'key' => 'movies', 'name' => 'Movies'],
                ['id' => 5, 'key' => 'tv', 'name' => 'TV'],
                ['id' => 6, 'key' => 'kids', 'name' => 'Kids'],
                ['id' => 7, 'key' => 'kids-2', 'name' => 'kids'],
            ],
            RowReference::Connection->value => [
                ['id' => 1, 'key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr'],
                ['id' => 2, 'key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex'],
                ['id' => 3, 'key' => 'plex-2', 'name' => 'Plex', 'type' => 'plex'],
            ],
            RowReference::RenamePreset->value => [
                ['id' => 8, 'key' => '', 'name' => 'By season'],
                ['id' => 9, 'key' => '', 'name' => 'Twice'],
                ['id' => 10, 'key' => '', 'name' => 'Twice'],
            ],
        ]);
    }
}
