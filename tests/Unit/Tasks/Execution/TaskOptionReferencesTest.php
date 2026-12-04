<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\RowReference;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\TaskOptionReferences;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Rename\RenameFromTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;
use Tests\Support\Tasks\TaskKeys;

/** The row ids of a task's options leave an installation as what they name, and land on the same thing or on nothing. */
final class TaskOptionReferencesTest extends TestCase
{
    public function testEveryKindOfOptionLandsOnTheSameThingUnderAnotherId(): void
    {
        $there = $this->install(['Movies' => 1, 'TV' => 2], ['Sonarr' => 1], ['By season' => 3]);
        $here = $this->install(['TV' => 1, 'Movies' => 2], ['Radarr' => 1, 'Sonarr' => 6], ['Flat' => 3, 'By season' => 5]);

        foreach ([
            [TaskKeys::scan('scan'), ['library_ids' => ['1', '2'], 'run_all' => false], ['library_ids' => ['2', '1'], 'run_all' => false]],
            [TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), ['library_id' => 2], ['library_id' => 1]],
            [TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => ['1']], ['connection_ids' => ['6']]],
            [TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '3', 'template' => ''], ['preset_id' => '5', 'template' => '']],
        ] as [$task, $options, $expected]) {
            foreach ([false, true] as $byName) {
                $file = $this->references()->export($task, $options, $there, $byName);
                $named = $file['references'] ?? [];
                self::assertCount(1, $named);
                self::assertSame([], array_intersect_key($file['options'], $named), 'No row id leaves in the option itself.');
                if ($byName) {
                    self::assertStringNotContainsString('"key"', (string) json_encode($named));
                }

                $read = $this->references()->import($task, $file['options'], $named, $here);

                self::assertSame(['', []], [$read->refusal, $read->leftOut]);
                self::assertEquals($expected, $read->options);
            }
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function valuesThatNameNothing(): iterable
    {
        yield 'an empty list' => [[]];
        yield 'zero' => [0];
        yield 'blank text' => [''];
        yield 'null' => [null];
    }

    /** Everything, as the option itself says it, travels as it is. */
    #[DataProvider('valuesThatNameNothing')]
    public function testAnOptionThatNamesNothingTravelsAsItIs(mixed $value): void
    {
        $task = TaskKeys::scan('scan');
        $file = $this->references()->export($task, ['library_ids' => $value], $this->install(['Movies' => 1]));

        self::assertSame(['options' => ['library_ids' => $value]], $file);
        self::assertSame(['library_ids' => $value], $this->references()->import($task, $file['options'], [], $this->install([]))->options);
    }

    public function testAListKeepsTheMembersThatAreHereAndNamesTheRest(): void
    {
        $file = $this->references()->export(TaskKeys::scan('scan'), ['library_ids' => ['1', '2']], $this->install(['Movies' => 1, 'TV' => 2]));

        $read = $this->references()->import(TaskKeys::scan('scan'), $file['options'], $file['references'] ?? null, $this->install(['Kids' => 1, 'TV' => 9]));

        self::assertSame(['', ['library_ids' => ['9']]], [$read->refusal, $read->options]);
        self::assertSame(['Its Libraries to Cover option came without the library “Movies”, which is not here.'], $read->leftOut);
    }

    /** An empty list covers every library, so a list that keeps no member is no list at all. */
    public function testAListThatKeepsNoMemberIsRefused(): void
    {
        $file = $this->references()->export(TaskKeys::scan('scan'), ['library_ids' => ['1', '2']], $this->install(['Movies' => 1, 'TV' => 2]));
        $read = $this->references()->import(TaskKeys::scan('scan'), $file['options'], $file['references'] ?? null, $this->install(['Kids' => 1]));

        self::assertSame('Its Libraries to Cover option names the library “Movies”, which is not here, and the library “TV”, which is not here.', $read->refusal);

        $gone = $this->references()->export(TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => ['5']], $this->install([]));
        self::assertSame(
            'Its Connections to Sync option names a connection that was already gone where the file was written.',
            $this->references()->import(TaskKeys::of(SyncTitleTagsSystemTask::class), $gone['options'], $gone['references'] ?? null, $this->install([], ['Sonarr' => 5]))->refusal,
        );
    }

    public function testOneValueThatIsNotHereIsRefused(): void
    {
        $file = $this->references()->export(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), ['library_id' => 1], $this->install(['Movies' => 1]));

        self::assertSame(
            'Its Library to Measure option names the library “Movies”, which is not here.',
            $this->references()->import(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), $file['options'], $file['references'] ?? null, $this->install(['Kids' => 1]))->refusal,
        );
    }

    /** An older file and a hand-edited one hold row ids, which name whatever has them here. */
    #[DataProvider('optionsOfAnOlderFile')]
    public function testARowIdInAnOptionIsNeverUsed(string $task, string $option, mixed $value, string $problem): void
    {
        $here = $this->install(['Movies' => 1], ['Sonarr' => 1], ['By season' => 1]);

        self::assertSame($problem, $this->references()->import($task, [$option => $value], null, $here)->refusal);
        self::assertSame([], $this->references()->import($task, [$option => $value], null, $here)->options);
    }

    /** @return iterable<string, array{string, string, mixed, string}> */
    public static function optionsOfAnOlderFile(): iterable
    {
        yield 'a list of libraries' => [TaskKeys::scan('scan'), 'library_ids', ['1'], 'Its Libraries to Cover option names a library by a number that means something only on the installation that wrote the file.'];
        yield 'libraries as text' => [TaskKeys::scan('scan'), 'library_ids', '1,2', 'Its Libraries to Cover option names a library by a number that means something only on the installation that wrote the file.'];
        yield 'one library' => [TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), 'library_id', 1, 'Its Library to Measure option names a library by a number that means something only on the installation that wrote the file.'];
        yield 'a connection' => [TaskKeys::of(SyncTitleTagsSystemTask::class), 'connection_ids', [1], 'Its Connections to Sync option names a connection by a number that means something only on the installation that wrote the file.'];
        yield 'a rename preset' => [TaskKeys::of(RenameFromTemplate::class), 'preset_id', '1', 'Its Template Preset option names a rename preset by a number that means something only on the installation that wrote the file.'];
    }

    public function testAReferenceThatCannotBeReadIsRefused(): void
    {
        $here = $this->install(['Movies' => 1]);
        foreach (['Movies', 7, true] as $references) {
            self::assertSame('What its options name cannot be read.', $this->references()->import(TaskKeys::scan('scan'), ['run_all' => false], $references, $here)->refusal);
        }
        foreach ([[], 'Movies', ['Movies'], [['name' => '']], [null]] as $entries) {
            self::assertNotSame('', $this->references()->import(TaskKeys::scan('scan'), [], ['library_ids' => $entries], $here)->refusal);
        }
        self::assertNotSame('', $this->references()->import(TaskKeys::scan('scan'), [], ['elsewhere' => [['name' => 'Movies']]], $here)->refusal);
        self::assertNotSame('', $this->references()->import(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), [], ['library_id' => [['name' => 'Movies'], ['name' => 'Movies']]], $here)->refusal);
    }

    /** A script task the file's installation has may be missing here, and nothing says what its options hold. */
    public function testAnOptionOfATaskThatIsNotHereIsRefusedWhenItMayHoldARow(): void
    {
        $here = $this->install(['Movies' => 1]);
        $references = $this->references();

        self::assertSame('', $references->import('ffffffff', ['tmdb_id' => 603], null, $here)->refusal);
        self::assertNotSame('', $references->import('ffffffff', ['connection_ids' => ['1']], null, $here, false)->refusal);
        self::assertNotSame('', $references->import('ffffffff', [], ['connection_ids' => [['name' => 'Sonarr']]], $here)->refusal);
        self::assertSame(['level' => 2], $references->import('ffffffff', ['level' => 2], null, $here, false)->options);
    }

    /** A script task may be gone where a preset of it is exported, and may be here where it is imported. */
    public function testARowIdOfATaskThatIsNotHereNeverLeaves(): void
    {
        $file = $this->references()->export('ffffffff', ['library_ids' => ['1'], 'connection_id' => 2, 'tmdb_id' => 603, 'level' => 2], $this->install(['Movies' => 1]));

        self::assertSame(['tmdb_id' => 603, 'level' => 2], $file['options']);
        self::assertSame(['library_ids' => [[]], 'connection_id' => [[]]], $file['references'] ?? null);
        self::assertNotSame('', $this->references()->import('ffffffff', $file['options'], $file['references'], $this->install(['Kids' => 1]))->refusal);
    }

    /** A page shows what an option names, also a row that was removed. */
    public function testAPageShowsTheNamesOfWhatAnOptionNames(): void
    {
        $here = $this->install(['Movies' => 1, '7' => 2], ['Sonarr' => 1], ['By season' => 3]);

        self::assertSame(['library_ids' => ['7', 'Movies', 'Removed Library']], $this->references()->names(TaskKeys::scan('scan'), ['library_ids' => ['2', 1, '7'], 'run_all' => false], $here));
        self::assertSame(['library_id' => ['Movies']], $this->references()->names(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), ['library_id' => 1], $here));
        self::assertSame(['connection_ids' => ['Sonarr', 'Removed Connection']], $this->references()->names(TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => ['1', '9']], $here));
        self::assertSame(['preset_id' => ['By season']], $this->references()->names(TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '3'], $here));
        self::assertSame(['preset_id' => ['Removed Rename Preset']], $this->references()->names(TaskKeys::of(RenameFromTemplate::class), ['preset_id' => '4'], $here));
        self::assertSame([], $this->references()->names(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), ['library_id' => 0], $here));
        self::assertSame([], $this->references()->names(TaskKeys::scan('scan'), ['library_ids' => []], $here));
    }

    /** A record such as a trashed copy is a row only its own installation has. */
    public function testAnOptionThatNamesARecordNeverTravels(): void
    {
        $registry = new TaskRegistry();
        $records = 0;
        foreach ($registry->all() as $definition) {
            foreach ($definition->getOptionsSchema() as $field) {
                if (!is_array($field) || RowReference::ofField($field) !== RowReference::Record || !is_string($field['key'])) {
                    continue;
                }
                $records++;
                $file = $this->references()->export($definition->getKey(), [$field['key'] => '["7"]'], $this->install([]));
                $read = $this->references()->import($definition->getKey(), $file['options'], $file['references'] ?? null, $this->install(['Movies' => 7]));
                self::assertStringEndsWith('names a record, which only the installation that wrote the file has.', $read->refusal);
            }
        }
        self::assertGreaterThan(5, $records);
    }

    /** Two ways of storing one list are the same options, so an import of an installation's own file changes nothing. */
    public function testIdsCompareByWhatTheyName(): void
    {
        self::assertSame(
            ['library_ids' => ['1', '2'], 'run_all' => false],
            $this->references()->canonical(TaskKeys::scan('scan'), ['library_ids' => [1, 2], 'run_all' => false]),
        );
    }

    private function references(): TaskOptionReferences
    {
        return new TaskOptionReferences(new TaskRegistry());
    }

    /**
     * @param array<array-key, int> $libraries ids by name
     * @param array<string, int> $connections ids by name
     * @param array<string, int> $renamePresets ids by name
     */
    private function install(array $libraries, array $connections = [], array $renamePresets = []): ReferenceIndex
    {
        return ReferenceDirectories::index([
            RowReference::Library->value      => self::rows($libraries, true),
            RowReference::Connection->value   => self::rows($connections, true),
            RowReference::RenamePreset->value => self::rows($renamePresets, false),
        ]);
    }

    /**
     * @param array<array-key, int> $ids by name
     * @return list<array{id: int, key: string, name: string}>
     */
    private static function rows(array $ids, bool $keyed): array
    {
        $rows = [];
        foreach ($ids as $name => $id) {
            $rows[] = ['id' => $id, 'key' => $keyed ? strtolower((string) $name) : '', 'name' => (string) $name];
        }

        return $rows;
    }
}
