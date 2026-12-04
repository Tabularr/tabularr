<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ResultFailureMustUseSubtypeHelperRule;

/**
 * @extends RuleTestCase<ResultFailureMustUseSubtypeHelperRule>
 */
final class ResultFailureMustUseSubtypeHelperRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResultFailureMustUseSubtypeHelperRule();
    }

    public function testFlagsGenericFailure(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/result-failure-must-use-subtype.php'],
            [
                [
                    'Use subtype helper over generic failure. Replace Result::failure(...) '
                    . 'with a typed factory: Result::commandFailure(), Result::databaseFailure(), '
                    . 'Result::dependencyFailure(), Result::fileNotFoundFailure(), Result::fileSizeFailure(), '
                    . 'Result::fileSystemFailure(), Result::invalidArgumentFailure(), '
                    . 'Result::invalidFileExtensionFailure(), Result::invalidJsonFailure(), '
                    . 'Result::invalidMetadataFailure(), Result::logicFailure(), Result::parsingFailure(), '
                    . 'Result::runtimeFailure(), Result::unexpectedValueFailure().',
                    15,
                ],
                [
                    'Use subtype helper over generic failure. Replace Result::failure(...) '
                    . 'with a typed factory: Result::commandFailure(), Result::databaseFailure(), '
                    . 'Result::dependencyFailure(), Result::fileNotFoundFailure(), Result::fileSizeFailure(), '
                    . 'Result::fileSystemFailure(), Result::invalidArgumentFailure(), '
                    . 'Result::invalidFileExtensionFailure(), Result::invalidJsonFailure(), '
                    . 'Result::invalidMetadataFailure(), Result::logicFailure(), Result::parsingFailure(), '
                    . 'Result::runtimeFailure(), Result::unexpectedValueFailure().',
                    21,
                ],
            ],
        );
    }
}
