<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\LogCategoryMustBeDeclaredRule;

/** @extends RuleTestCase<LogCategoryMustBeDeclaredRule> */
final class LogCategoryMustBeDeclaredRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        require_once __DIR__ . '/../../PHPStan/data/log-category-must-be-declared.php';

        return new LogCategoryMustBeDeclaredRule();
    }

    public function testCategoriesAreDerivedOrDeclaredAcrossLoggingBoundaries(): void
    {
        $message = 'Log categories use LogCategory::forClass(), a LogChannel constant or a ConsoleLabel constant, never an arbitrary string.';
        $lines = [24, 25, 26, 27, 28, 29, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40, 70];
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/log-category-must-be-declared.php'],
            array_map(static fn(int $line): array => [$message, $line], $lines),
        );
    }
}
