<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ClassConstantMustDeclareTypeRule;

/**
 * @extends RuleTestCase<ClassConstantMustDeclareTypeRule>
 */
final class ClassConstantMustDeclareTypeRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ClassConstantMustDeclareTypeRule();
    }

    public function testReportsEveryUntypedClassConstantAndAllowsDeclaredTypesAndGlobals(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/class-constant-must-declare-type.php'],
            [
                ['Constant CLASS_TEXT has no declared type. Declare its type.', 11],
                ['Constant CLASS_NUMBER has no declared type. Declare its type.', 12],
                ['Constant FIRST has no declared type. Declare its type.', 13],
                ['Constant SECOND has no declared type. Declare its type.', 14],
                ['Constant CLASS_FINAL has no declared type. Declare its type.', 15],
                ['Constant lowerNamed has no declared type. Declare its type.', 16],
                ['Constant INTERFACE_TEXT has no declared type. Declare its type.', 21],
                ['Constant TRAIT_TEXT has no declared type. Declare its type.', 26],
                ['Constant DEFAULT_CASE has no declared type. Declare its type.', 33],
                ['Constant ANONYMOUS_TEXT has no declared type. Declare its type.', 38],
            ],
        );
    }
}
