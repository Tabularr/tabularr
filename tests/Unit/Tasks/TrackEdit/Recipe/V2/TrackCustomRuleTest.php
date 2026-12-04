<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\TestCase;

final class TrackCustomRuleTest extends TestCase
{
    public function testStoresOnlyTheEditsThatAreNotOnLeave(): void
    {
        $rule = TrackRecipeV2Factory::customRule(
            '0b9a8c7d-6e5f-4a3b-9c2d-1e0f9a8b7c6d',
            true,
            new TrackConditionGroup('all', false, [
                new TrackCondition('format', 'equals', 'MLP FBA'),
                new TrackCondition('forced', 'is_false', null),
            ]),
            new TrackEdits(
                disposition: 'remove',
                baseTitleOperation: 'language_name',
                flags: ['default' => TrackFlagEdit::Off, 'forced' => TrackFlagEdit::Leave],
            ),
        );

        self::assertSame([
            'id' => '0b9a8c7d-6e5f-4a3b-9c2d-1e0f9a8b7c6d',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'format', 'operator' => 'equals', 'value' => 'MLP FBA'],
                ['kind' => 'condition', 'field' => 'forced', 'operator' => 'is_false'],
            ]],
            'edits' => [
                'disposition' => 'remove',
                'language' => ['operation' => 'leave'],
                'base_title' => ['operation' => 'language_name'],
                'title_transforms' => [],
                'flags' => ['default' => 'off'],
            ],
        ], $rule->toArray());
    }
}
