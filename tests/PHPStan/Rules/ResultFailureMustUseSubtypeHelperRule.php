<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags calls to the generic {@see Result::failure()} and steers developers
 * toward the subtype-specific helpers instead.
 *
 * Detected (flagged):
 *   Result::failure('something went wrong')
 *   Result::failure('boom', LogLevel::Warning)
 *
 * Allowed (not flagged):
 *   Result::commandFailure(...)
 *   Result::databaseFailure(...)
 *   Result::runtimeFailure(...)
 *   ... (any other *Failure subtype helper)
 *
 * @implements Rule<StaticCall>
 */
final class ResultFailureMustUseSubtypeHelperRule implements Rule
{
    /** All known failure-subtype factory method names on {@see Result}. */
    private const array FAILURE_SUBTYPE_HELPERS = [
        'commandFailure',
        'databaseFailure',
        'dependencyFailure',
        'fileNotFoundFailure',
        'fileSizeFailure',
        'fileSystemFailure',
        'invalidArgumentFailure',
        'invalidFileExtensionFailure',
        'invalidJsonFailure',
        'invalidMetadataFailure',
        'logicFailure',
        'parsingFailure',
        'runtimeFailure',
        'unexpectedValueFailure',
    ];

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof StaticCall);

        // Only interested in static calls on the Result class.
        if (
            !$node->class instanceof Name
            || strtolower($node->class->getLast()) !== 'result'
        ) {
            return [];
        }

        if (!$node->name instanceof Identifier) {
            return [];
        }

        $methodName = $node->name->toString();

        // Must be exactly 'failure'. Not a subtype helper whose name
        // happens to end with 'Failure' (case-insensitive match is fine).
        if (strtolower($methodName) !== 'failure') {
            return [];
        }

        $helperList = implode(', ', array_map(
            static fn(string $name): string => 'Result::' . $name . '()',
            self::FAILURE_SUBTYPE_HELPERS,
        ));

        return [
            RuleErrorBuilder::message(
                'Use subtype helper over generic failure. Replace Result::failure(...) '
                . 'with a typed factory: ' . $helperList . '.',
            )
                ->identifier('result.genericFailure')
                ->build(),
        ];
    }
}
