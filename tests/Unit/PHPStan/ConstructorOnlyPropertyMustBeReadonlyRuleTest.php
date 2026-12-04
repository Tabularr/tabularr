<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Collectors\ClassPropertyMutationCollector;
use Tests\PHPStan\Collectors\ConstructorOnlyPropertyCollector;
use Tests\PHPStan\Collectors\PropertyMutationCollector;
use Tests\PHPStan\Rules\ConstructorOnlyPropertyMustBeReadonlyRule;

/**
 * Pins constructor initialization and intentional property mutation.
 * @extends RuleTestCase<ConstructorOnlyPropertyMustBeReadonlyRule>
 */
final class ConstructorOnlyPropertyMustBeReadonlyRuleTest extends RuleTestCase
{
    private bool $sourceOnly = false;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/constructor-only-property.neon'];
    }

    protected function getRule(): Rule
    {
        return new ConstructorOnlyPropertyMustBeReadonlyRule();
    }

    protected function getCollectors(): array
    {
        $mutations = new PropertyMutationCollector();
        return [new ConstructorOnlyPropertyCollector(sourceOnly: $this->sourceOnly), $mutations, new ClassPropertyMutationCollector($mutations)];
    }

    public function testReportsPromotedAssignedConditionalTraitAndAnonymousProperties(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/constructor-only-property-flagged.php'], [
            ['Property App\\ReadonlyFixtures\\PromotedDependencies::$privateDependency is written only in __construct(). Declare it readonly.', 10],
            ['Property App\\ReadonlyFixtures\\PromotedDependencies::$protectedValue is written only in __construct(). Declare it readonly.', 11],
            ['Property App\\ReadonlyFixtures\\PromotedDependencies::$publicValue is written only in __construct(). Declare it readonly.', 12],
            ['Property App\\ReadonlyFixtures\\AssignedDependencies::$dependency is written only in __construct(). Declare it readonly.', 18],
            ['Property App\\ReadonlyFixtures\\AssignedDependencies::$value is written only in __construct(). Declare it readonly.', 19],
            ['Property App\\ReadonlyFixtures\\AssignedDependencies::$payload is written only in __construct(). Declare it readonly.', 20],
            ['Property App\\ReadonlyFixtures\\ConditionalInitialization::$value is written only in __construct(). Declare it readonly.', 37],
            ['Property App\\ReadonlyFixtures\\UsesConstructorDependency::$dependency is written only in __construct(). Declare it readonly.', 51],
            ['Property anonymous class::$dependency is written only in __construct(). Declare it readonly.', 60],
            ['Property App\\ReadonlyFixtures\\ArrayAccessMutation::$items is written only in __construct(). Declare it readonly.', 65],
        ]);
    }

    public function testAllowsReadonlyUntypedStaticAndMutableProperties(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/constructor-only-property-allowed.php'], []);
    }

    public function testAllowsWritesFromAnotherFileSubclassCloneWithReferencesAndReflection(): void
    {
        $this->analyse([
            __DIR__ . '/../../PHPStan/data/constructor-only-property-external.php',
            __DIR__ . '/../../PHPStan/data/constructor-only-property-writers.php',
        ], []);
    }

    public function testLimitsCandidatesToTheApplicationSourceFolder(): void
    {
        $this->sourceOnly = true;
        $this->analyse([__DIR__ . '/../../PHPStan/data/constructor-only-property-flagged.php'], []);
    }
}
