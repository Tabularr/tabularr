<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Web\Services\TrackEditor\TrackCustomRuleFormMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises list caps, insertion boundaries and preservation of later rules. */
final class TrackCustomRuleFormMapperMutationTest extends TestCase
{
    #[DataProvider('invalidTargets')]
    public function testAnEditRequiresTheEntireTargetToMatch(string $target): void
    {
        $rules = TrackCustomRuleFormMapper::state([['id' => 'first', 'actions' => [['type' => 'remove']]]]);

        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', $target, -1));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTargets(): iterable
    {
        yield 'prefix' => ['xcustom_rules.0.actions'];
        yield 'suffix' => ['custom_rules.0.actions.extra'];
        yield 'too many index digits' => ['custom_rules.0000.actions'];
    }

    /** @param 'conditions'|'actions' $list */
    #[DataProvider('rowLists')]
    public function testAddingARowHonorsTheFiftyItemCap(string $list): void
    {
        $rules = TrackCustomRuleFormMapper::state([['id' => 'first', $list => array_fill(0, 50, ['value' => 'en'])]]);

        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.' . $list, 49));
        $rules = TrackCustomRuleFormMapper::state([['id' => 'first', $list => array_fill(0, 49, ['value' => 'en'])]]);
        self::assertCount(50, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.' . $list, 48)[0][$list]);
    }

    /** @param 'conditions'|'actions' $list */
    #[DataProvider('rowLists')]
    public function testAddingBeforeTheFirstRowDoesNotCopyItsSourceOrDisplaceIt(string $list): void
    {
        $rules = TrackCustomRuleFormMapper::state([['id' => 'first', $list => [['source' => 'text', 'type' => 'remove', 'value' => 'sentinel']]]]);
        $edited = TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.' . $list, -1);

        self::assertSame($rules[0][$list][0], $edited[0][$list][1]);
        if ($list === 'conditions') {
            self::assertSame('audio', $edited[0]['conditions'][0]['source']);
        } else {
            self::assertSame('language', $edited[0]['actions'][0]['type']);
        }
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.' . $list, -2));
        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules.0.' . $list, 1));
    }

    /** @return iterable<string, array{'conditions'|'actions'}> */
    public static function rowLists(): iterable
    {
        yield 'conditions' => ['conditions'];
        yield 'actions' => ['actions'];
    }

    public function testAddingARuleHonorsTheFiftyRuleCap(): void
    {
        $rules = TrackCustomRuleFormMapper::state(array_fill(0, 50, ['id' => 'first']));

        self::assertSame($rules, TrackCustomRuleFormMapper::applyEdit($rules, 'add', 'custom_rules', -1));
        self::assertCount(50, TrackCustomRuleFormMapper::applyEdit(array_slice($rules, 0, 49), 'add', 'custom_rules', -1));
    }

    public function testAKeptRuleDoesNotStopSerializationOfTheFollowingRule(): void
    {
        $rules = TrackCustomRuleFormMapper::state([['id' => 'legacy', 'kept' => '{invalid'], ['id' => 'next', 'enabled' => '1']]);
        $recipe = TrackCustomRuleFormMapper::toRecipe($rules);

        self::assertCount(2, $recipe);
        self::assertSame('{invalid', $recipe[0]);
        self::assertIsArray($recipe[1]);
        self::assertSame('next', $recipe[1]['id']);
    }
}
