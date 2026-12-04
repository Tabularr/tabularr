<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Web\Services\MediaResultLayoutComposer;
use PHPUnit\Framework\TestCase;

final class MediaResultLayoutComposerTest extends TestCase
{
    /** Duplicate declarations preserve the first preset config and one copy of each column. */
    public function testDuplicateLayoutsKeepMetadataAndScrollingColumns(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [
                ['key' => 'file.filename', 'pinned' => true],
                ['key' => 'general.duration', 'width' => '120px'],
                ['key' => 'general.duration', 'width' => '900px'],
                ['key' => 'file.file_size', 'pinned' => true],
                ['key' => 'file.file_size', 'pinned' => true],
                ['key' => ''],
            ],
            [['key' => 'task_result.extra', 'pinned' => true, 'meta' => ['label' => 'Extra']]],
            [
                ['column' => 'file.filename'], ['column' => 'general.duration'],
                ['column' => 'general.duration'], ['result' => 'extra'], ['result' => 'extra'],
                ['result' => 'missing'], ['column' => 'file.file_size'],
            ],
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked', 'not_match' => 'Tracked']),
        );
        self::assertSame(['file.filename', 'task_result.match', 'general.duration', 'task_result.extra', 'file.file_size'], self::keys($columns));
        self::assertSame('120px', $columns[2]['width']);
        self::assertSame(['label' => 'Extra', 'task_block' => true], $columns[3]['meta']);
        self::assertFalse($columns[3]['pinned']);
        self::assertSame([
            'label' => 'Result', 'type' => 'text', 'scope' => 'match', 'source' => 'task_result', 'task_block' => true,
            'words' => ['match' => 'Untracked', 'related' => 'Related', 'not_match' => 'Tracked'],
        ], $columns[1]['meta']);
    }

    /** Hidden context does not stop later stored results or allow duplicate preset tails. */
    public function testHiddenContextContinuesToLaterResultsAndDeduplicatesTheTail(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [['key' => 'general.duration'], ['key' => 'file.file_size', 'pinned' => true], ['key' => 'file.file_size']],
            [['key' => 'task_result.extra'], ['key' => 'task_result.other', 'pinned' => true, 'meta' => 'bad']],
            [['column' => 'general.duration'], ['result' => 'extra']],
            null,
            false,
        );
        self::assertSame(['file.filename', 'task_result.extra', 'task_result.other', 'file.file_size'], self::keys($columns));
        self::assertSame(['task_block' => true], $columns[2]['meta']);
        foreach (array_slice($columns, 1) as $column) {
            self::assertFalse($column['pinned']);
        }
    }

    /** Disabled and malformed comparisons leave the visible columns intact. */
    public function testInactiveComparisonsDoNotAddOperands(): void
    {
        $columns = [['key' => 'file.filename', 'pinned' => true], ['key' => 'general.duration']];
        self::assertSame($columns, (new MediaResultLayoutComposer())->withComparisonColumns($columns, [
            ['enabled' => false, 'source' => 'general', 'field' => 'file_size', 'compare_to' => ['source' => 'general', 'field' => 'duration']],
            ['source' => 'general', 'field' => 'file_size'],
            ['source' => '', 'field' => '', 'compare_to' => 'bad'],
            ['source' => 'unknown', 'field' => 'unknown', 'compare_to' => []],
        ]));
    }

    /** A comparison inserts after the task block and preserves a contiguous pinned prefix. */
    public function testComparisonInsertionPreservesTheUnrelatedTail(): void
    {
        $columns = (new MediaResultLayoutComposer())->withComparisonColumns([
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'general.duration', 'task_block' => true, 'enabled' => false],
            ['key' => 'file.file_size', 'pinned' => true],
            ['key' => 'general.file_size', 'width' => '144px'],
            ['key' => 'title.title', 'pinned' => true],
        ], [[
            'source' => 'general', 'field' => 'duration',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ]]);
        self::assertSame(['file.filename', 'general.duration', 'general.file_size', 'file.file_size', 'title.title'], self::keys($columns));
        self::assertTrue($columns[0]['pinned']);
        self::assertTrue($columns[1]['enabled']);
        self::assertSame('144px', $columns[2]['width']);
        self::assertTrue($columns[2]['enabled']);
        self::assertTrue($columns[2]['comparison_block']);
        foreach (array_slice($columns, 2) as $column) {
            self::assertFalse($column['pinned']);
        }
    }

    /** Metadata can identify a task operand without a top-level task marker. */
    public function testMetadataTaskOperandsKeepTheirPosition(): void
    {
        $columns = (new MediaResultLayoutComposer())->withComparisonColumns([
            ['key' => 'file.filename', 'pinned' => true],
            ['key' => 'general.duration', 'pinned' => false, 'enabled' => false, 'meta' => ['task_block' => true]],
            ['key' => 'general.file_size', 'pinned' => true, 'enabled' => false, 'meta' => ['task_block' => true]],
        ], [[
            'source' => 'general', 'field' => 'duration',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ]]);
        self::assertSame(['file.filename', 'general.duration', 'general.file_size'], self::keys($columns));
        self::assertTrue($columns[1]['enabled']);
        self::assertTrue($columns[2]['enabled']);
        self::assertFalse($columns[2]['pinned']);
        self::assertArrayNotHasKey('comparison_block', $columns[2]);
    }

    public function testTaskLayoutAddsFilenameMovesPresetColumnsAndPreservesTheirDisplayConfig(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [
                ['key' => 'general.duration', 'width' => '300px', 'format' => 'clock', 'pinned' => true],
                ['key' => 'file.file_path', 'pinned' => true],
            ],
            [
                ['key' => 'task_result.average_duration', 'pinned' => true, 'meta' => ['label' => 'Average']],
                ['key' => 'task_result.extra', 'pinned' => true, 'meta' => ['label' => 'Extra']],
            ],
            [
                ['column' => 'general.duration'],
                ['result' => 'average_duration'],
                ['result' => 'missing_from_old_snapshot'],
            ],
            self::finder(),
        );

        self::assertSame([
            'file.filename',
            'task_result.match',
            'general.duration',
            'task_result.average_duration',
            'task_result.extra',
            'file.file_path',
        ], self::keys($columns));
        self::assertSame('300px', $columns[2]['width']);
        self::assertSame('clock', $columns[2]['format']);
        foreach (array_slice($columns, 1) as $column) {
            self::assertFalse($column['pinned'] ?? false);
        }
    }

    public function testRemovedTaskSnapshotRendersWithoutContextHints(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [['key' => 'file.filename'], ['key' => 'file.file_size']],
            [['key' => 'task_result.recorded', 'meta' => ['label' => 'Recorded']]],
            [],
            null,
        );

        self::assertSame(
            ['file.filename', 'task_result.recorded', 'file.file_size'],
            self::keys($columns),
        );
    }

    public function testHidingContextRemovesDeclaredLiveColumnsAndKeepsStoredResults(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [
                ['key' => 'general.duration', 'width' => '300px'],
                ['key' => 'file.file_size'],
            ],
            [['key' => 'task_result.average_duration', 'meta' => ['label' => 'Average']]],
            [['column' => 'general.duration'], ['result' => 'average_duration']],
            self::finder(),
            false,
        );

        self::assertSame([
            'file.filename',
            'task_result.match',
            'task_result.average_duration',
            'file.file_size',
        ], self::keys($columns));
    }

    public function testComparisonOverlayFollowsTaskBlockAndMovesExistingOperandsWithoutDuplicates(): void
    {
        $composer = new MediaResultLayoutComposer();
        $base = $composer->compose(
            [
                ['key' => 'file.filename'],
                ['key' => 'general.file_size', 'width' => '300px'],
                ['key' => 'general.duration'],
            ],
            [['key' => 'task_result.average_duration', 'meta' => ['label' => 'Average']]],
            [['column' => 'general.duration'], ['result' => 'average_duration']],
            self::finder(),
        );

        $columns = $composer->withComparisonColumns($base, [
            [
                'source' => 'general', 'field' => 'file_size', 'operator' => 'gt', 'enabled' => true,
                'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_file_size'],
            ],
            [
                'source' => 'general', 'field' => 'file_size', 'operator' => 'lt', 'enabled' => true,
                'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_file_size'],
            ],
        ]);

        self::assertSame([
            'file.filename',
            'task_result.match',
            'general.duration',
            'task_result.average_duration',
            'general.file_size',
            'calc_volume.avg_file_size',
        ], self::keys($columns));
        self::assertSame('300px', $columns[4]['width']);
        self::assertTrue($columns[4]['comparison_block']);
        self::assertTrue($columns[5]['comparison_block']);
    }

    public function testRequiredTaskColumnsAreVisibleAndPinnedColumnsRemainAContiguousPrefix(): void
    {
        $columns = (new MediaResultLayoutComposer())->compose(
            [
                ['key' => 'file.filename', 'enabled' => false, 'pinned' => true],
                ['key' => 'general.duration', 'enabled' => false, 'pinned' => true],
                ['key' => 'file.file_size', 'enabled' => true, 'pinned' => true],
            ],
            [['key' => 'task_result.average_duration', 'enabled' => false]],
            [['column' => 'general.duration'], ['result' => 'average_duration']],
            self::finder(),
        );

        self::assertSame(
            ['file.filename', 'task_result.match', 'general.duration', 'task_result.average_duration', 'file.file_size'],
            self::keys($columns),
        );
        foreach (array_slice($columns, 0, 4) as $column) {
            self::assertTrue($column['enabled']);
        }
        self::assertTrue($columns[0]['pinned']);
        foreach (array_slice($columns, 1) as $column) {
            self::assertFalse($column['pinned'] ?? false);
        }
    }

    public function testComparisonOperandAlreadyOwnedByTaskBlockStaysPairedWithItsResult(): void
    {
        $composer = new MediaResultLayoutComposer();
        $base = $composer->compose(
            [['key' => 'file.filename'], ['key' => 'general.duration', 'enabled' => false]],
            [['key' => 'task_result.average_duration']],
            [['column' => 'general.duration'], ['result' => 'average_duration']],
            self::finder(),
        );

        $columns = $composer->withComparisonColumns($base, [[
            'source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => [],
            'compare_to' => ['source' => 'calc_volume', 'field' => 'avg_duration'],
        ]]);

        self::assertSame([
            'file.filename',
            'task_result.match',
            'general.duration',
            'task_result.average_duration',
            'calc_volume.avg_duration',
        ], self::keys($columns));
        self::assertTrue($columns[2]['enabled']);
        self::assertArrayNotHasKey('comparison_block', $columns[2]);
        self::assertTrue($columns[4]['comparison_block']);
    }

    public function testNewOperandsFollowTheMetadataTaskBlock(): void
    {
        $columns = (new MediaResultLayoutComposer())->withComparisonColumns([
            ['key' => 'file.filename'],
            ['key' => 'general.duration', 'meta' => ['task_block' => true]],
            ['key' => 'file.file_path'],
        ], [[
            'source' => 'general', 'field' => 'duration',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ]]);

        self::assertSame(
            ['file.filename', 'general.duration', 'general.file_size', 'file.file_path'],
            array_column($columns, 'key'),
        );
    }

    /** A Finder task on the default result words. */
    private static function finder(): TaskResultWording
    {
        return TaskResultWording::forProfile(TaskResultProfile::Finder);
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @return list<string>
     */
    private static function keys(array $columns): array
    {
        return array_map(
            static fn(array $column): string => is_string($column['key'] ?? null) ? $column['key'] : '',
            $columns,
        );
    }

    /** A block's last column closes it, whether a plain column follows or the row ends. */
    public function testTaskBlockEndsAreTheLastColumnOfEachBlock(): void
    {
        $ends = MediaResultLayoutComposer::taskBlockEnds(
            ['file.filename', 'task_result.a', 'general.duration', 'file.file_size', 'task_result.b'],
            ['general.duration' => ['task_block' => true]],
        );

        self::assertSame(['general.duration' => true, 'task_result.b' => true], $ends);
    }

    /** A table with no task block has nothing to close. */
    public function testTaskBlockEndsIsEmptyWithoutATaskBlock(): void
    {
        self::assertSame([], MediaResultLayoutComposer::taskBlockEnds(['file.filename', 'file.file_size'], []));
    }
}
