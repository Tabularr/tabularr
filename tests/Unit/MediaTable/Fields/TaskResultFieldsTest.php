<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the shape a recorded value takes as a sort key, a filter operand and a style operand. */
final class TaskResultFieldsTest extends TestCase
{
    public function testAResultKeyNamesItsField(): void
    {
        self::assertSame('deviation_pct', TaskResultFields::fieldOfKey('task_result.deviation_pct'));
        self::assertSame('match', TaskResultFields::fieldOfKey('task_result.match'));
        self::assertNull(TaskResultFields::fieldOfKey('file.file_path'));
        self::assertNull(TaskResultFields::fieldOfKey('task_result.'));
        self::assertNull(TaskResultFields::fieldOfKey('task_result.bad"key'));
        self::assertNull(TaskResultFields::fieldOfKey('task_result.Upper'));
    }

    public function testAResultKeyIsItsOwnSortKey(): void
    {
        self::assertSame('task_result.deviation_pct', MediaTableMetadata::normalizeSortKey('Task_Result.Deviation_Pct'));
        self::assertSame('file.file_path', MediaTableMetadata::normalizeSortKey('task_result.bad key'));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function kinds(): iterable
    {
        yield 'the Result column' => ['text', 'match', TaskResultFields::KIND_RESULT, 'text'];
        yield 'a percentage' => ['decimal', 'file', TaskResultFields::KIND_NUMBER, 'decimal'];
        yield 'a group size' => ['bytes', 'group', TaskResultFields::KIND_NUMBER, 'bytes'];
        yield 'a duration' => ['seconds', 'group', TaskResultFields::KIND_NUMBER, 'seconds'];
        yield 'a count' => ['integer', 'file', TaskResultFields::KIND_NUMBER, 'integer'];
        yield 'a bitrate' => ['bitrate', 'group', TaskResultFields::KIND_NUMBER, 'bitrate'];
        yield 'a name' => ['text', 'file', TaskResultFields::KIND_TEXT, 'text'];
        yield 'an unknown type' => ['swatch', 'file', TaskResultFields::KIND_TEXT, 'text'];
    }

    #[DataProvider('kinds')]
    public function testAColumnsTypeDecidesHowItComparesAndParses(string $type, string $scope, string $kind, string $filterType): void
    {
        self::assertSame($kind, TaskResultFields::kind($type, $scope));
        self::assertSame($filterType, TaskResultFields::filterType($type, $scope));
    }

    public function testEachKindOffersItsOperators(): void
    {
        self::assertSame(['eq', 'neq'], TaskResultFields::operators(TaskResultFields::KIND_RESULT));
        self::assertContains('gt', TaskResultFields::operators(TaskResultFields::KIND_NUMBER));
        self::assertNotContains('contains', TaskResultFields::operators(TaskResultFields::KIND_NUMBER));
        self::assertContains('contains', TaskResultFields::operators(TaskResultFields::KIND_TEXT));
        self::assertNotContains('gt', TaskResultFields::operators(TaskResultFields::KIND_TEXT));
    }

    public function testASavedRuleIsCheckedForItsShapeAlone(): void
    {
        self::assertTrue(TaskResultFields::acceptsRule('deviation_pct', 'gt'));
        self::assertTrue(TaskResultFields::acceptsRule('resolution', 'contains'));
        self::assertTrue(TaskResultFields::acceptsRule('match', 'eq'));
        self::assertFalse(TaskResultFields::acceptsRule('match', 'gt'), 'The Result field compares states for equality only.');
        self::assertFalse(TaskResultFields::acceptsRule('deviation_pct', 'has_any'));
        self::assertFalse(TaskResultFields::acceptsRule('bad key', 'eq'));
    }
}
