<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\TaskSkipReasonMustBeDeclaredRule;

/**
 * @extends RuleTestCase<TaskSkipReasonMustBeDeclaredRule>
 */
final class TaskSkipReasonMustBeDeclaredRuleTest extends RuleTestCase
{
    private const string NS = 'Tests\\PHPStan\\data\\TaskSkip\\';

    private const string UNDECLARED = ' gives a reason that is not a declared constant. Declare it as a string constant carrying #[SkipReason] and pass TaskSkip::of(self::NAME), so the task\'s manual page lists it.';

    protected function getRule(): Rule
    {
        return new TaskSkipReasonMustBeDeclaredRule(
            skipClass: 'App\\Tasks\\Batch\\Results\\TaskSkip',
            attributeClass: 'App\\Tasks\\Batch\\Results\\SkipReason',
            itemResultClass: 'App\\Tasks\\Batch\\Results\\ItemResult',
            outcomeClass: 'App\\Tasks\\Batch\\Results\\ProcessOutcome',
            baseProcessorClass: 'App\\Tasks\\Batch\\Processors\\AbstractBatchProcessor',
            coveredNamespacePrefixes: [self::NS],
            engineNamespacePrefixes: [self::NS . 'Engine'],
        );
    }

    /**
     * A declared reason passes through every call that takes one, a reason given as text is
     * flagged at each call, and a malformed declaration is named.
     */
    public function testHoldsReasonsToDeclaredConstants(): void
    {
        $files = array_map(
            static fn(string $class): string => __DIR__ . '/../../PHPStan/data/TaskSkip/' . $class . '.php',
            ['DeclaredTask', 'FreeTextTask', 'BadConstructionTask', 'DeclaredElsewhere', 'NotATask'],
        );
        $notConstant = 'TaskSkip::of() in ' . self::NS . 'BadConstructionTask takes something other than the task\'s own constant. Pass self::NAME, where NAME is a string constant carrying #[SkipReason].';
        $when        = self::NS . 'BadConstructionTask::NO_PERIOD\'s #[SkipReason] needs a when that ends in a period.';

        $this->analyse($files, [
            [$notConstant, 28],
            [$notConstant, 29],
            [self::NS . 'BadConstructionTask::UNDECLARED is passed to TaskSkip::of() but carries no #[SkipReason]. Add it, with the sentence that says when the task gives the reason.', 30],
            [$when, 31],
            [self::NS . 'BadConstructionTask::LOWERCASE is shown as a report, so it starts with a capital, a digit or a placeholder and ends with no period.', 32],
            [$when, 33],
            ['TaskSkip::of(' . self::NS . 'BadConstructionTask::NO_PERIOD) leaves {count} unfilled. Pass count: with its value.', 33],
            [$when, 34],
            ['TaskSkip::of(' . self::NS . 'BadConstructionTask::NO_PERIOD) passes size, which the reason has no placeholder for.', 34],
            [self::NS . 'BadConstructionTask::LOWERCASE is shown as a report, so it starts with a capital, a digit or a placeholder and ends with no period.', 35],
            [self::NS . 'BadConstructionTask::LOWERCASE is shown as a report, so it starts with a capital, a digit or a placeholder and ends with no period.', 36],
            [self::NS . 'BadConstructionTask::NOT_GENERAL is the general reason of TaskSkip::fromNotes(), which stands only where the notes give different causes, so it says how many parts were left and for how many causes with {count} and {reasons}.', 36],
            [self::NS . 'FreeTextTask' . self::UNDECLARED, 19],
            [self::NS . 'FreeTextTask' . self::UNDECLARED, 22],
            [self::NS . 'FreeTextTask' . self::UNDECLARED, 25],
            [self::NS . 'FreeTextTask' . self::UNDECLARED, 28],
            [self::NS . 'FreeTextTask' . self::UNDECLARED, 31],
            ['TaskSkip::of() is called in ' . self::NS . 'NotATask, which is not a task. The manual page lists the reasons a task and its parents declare, so build the reason in the task.', 21],
            [self::NS . 'NotATask' . self::UNDECLARED, 27],
        ]);
    }

    /**
     * A trait the task uses may declare the reasons and build them, as the subtitle plan
     * admissions' traits do, and its calls are checked in the task that uses it.
     */
    public function testATraitTheTaskUsesMayDeclareItsReasons(): void
    {
        $this->analyse([
            __DIR__ . '/../../PHPStan/data/TaskSkip/DeclaresSharedSkips.php',
            __DIR__ . '/../../PHPStan/data/TaskSkip/TraitDeclaredTask.php',
        ], [
            ['TaskSkip::of(' . self::NS . 'TraitDeclaredTask::SHARED_COUNT) leaves {count} unfilled. Pass count: with its value.', 25],
        ]);
    }
}
