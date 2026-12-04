<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Models\Result;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags any call to {@see Result::markHandled()} outside of {@see \App\Core\Utils\ResultHandler}.
 *
 * `markHandled()` is public only so `ResultHandler::log()` can stamp a Result as
 * logged (making a second `->log()` a no-op). Calling it anywhere else silently
 * satisfies the "every Result must be logged" contract *without ever logging the
 * message*. The exact swallowed-failure the contract exists to prevent. Log the
 * Result instead.
 *
 * Allowed callers: `App\Core\Utils\ResultHandler` (the sanctioned stamper),
 * `App\Core\Models\Result` (the definition site), and `ResultHandlerTest` (which
 * legitimately pre-marks a Result to exercise the idempotency path).
 *
 * @implements Rule<MethodCall>
 */
final class ResultMarkHandledOutsideHandlerRule implements Rule
{
    private const array ALLOWED_CLASSES = [
        'App\Core\Utils\ResultHandler',
        'App\Core\Models\Result',
        'Tests\Unit\Core\Utils\ResultHandlerTest',
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (
            !$node->name instanceof Node\Identifier
            || strtolower($node->name->toString()) !== 'markhandled'
        ) {
            return [];
        }

        // Only care when the receiver is actually a Result.
        $receiverType = $scope->getType($node->var);
        if (!(new ObjectType(Result::class))->isSuperTypeOf($receiverType)->yes()) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if (
            $classReflection !== null
            && in_array($classReflection->getName(), self::ALLOWED_CLASSES, true)
        ) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Result::markHandled() may only be called by ResultHandler — '
                . 'log the result instead of marking it handled.',
            )
                ->identifier('result.markHandledOutsideHandler')
                ->build(),
        ];
    }
}
