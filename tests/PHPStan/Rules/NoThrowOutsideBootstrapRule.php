<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Throw_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags every `throw` statement outside an allowlisted set of bootstrap/fatal
 * paths, directly enforcing the "Never throw exceptions unless truly no
 * alternative" rule from CODING_STANDARDS.
 *
 * A `throw` halts the current execution path and bypasses the Result
 * error-as-values pattern. The only legitimate places to throw are:
 *
 *  1. Container / kernel boot. Where no Result infrastructure exists yet
 *     and a failure is truly unrecoverable (e.g. App\Kernel\Bootstrap,
 *     App\Web\WebKernel).
 *  2. Exception class definitions. Any class implementing {@see \Throwable}
 *     inherently contains `throw` statements in its own constructor/methods.
 *
 * Every other `throw` should be replaced with a `Result::*Failure()` that is
 * propagated up the call chain and logged at the boundary via
 * `ResultHandler::log()`.
 *
 * @implements Rule<Throw_>
 */
final class NoThrowOutsideBootstrapRule implements Rule
{
    /**
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                     throws are permitted (container build,
     *                                     kernel boot, etc.).
     * @param string[] $entryPointPaths Directories ('web', 'bin') whose
     *                                     file-scope scripts may throw. See
     *                                     {@see EntryPointScope}.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
        private readonly array $entryPointPaths = [],
    ) {}

    public function getNodeType(): string
    {
        return Throw_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Throw_);

        $classReflection = $scope->getClassReflection();

        // Exception/error class definitions are inherently allowed to throw.
        // their entire purpose is to surface fatal conditions.
        if ($classReflection !== null && $classReflection->is(\Throwable::class)) {
            return [];
        }

        // Explicitly allowlisted bootstrap/kernel classes.
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        // Application entry points. The file-scope scripts under bin/ and web/. Have
        // nowhere to return a failure TO: the Result chain this rule protects starts
        // inside the container they are still building. Throwing is the correct end of
        // the line for them. See {@see EntryPointScope} for why this is keyed on the
        // file's directory and not on "has no enclosing class".
        if ($classReflection === null && EntryPointScope::matches($scope, $this->entryPointPaths)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'throw is not allowed outside bootstrap/fatal paths. '
                . 'Use Result::failure() instead and propagate it up the call chain '
                . '(log at the boundary via ResultHandler::log()).',
            )
                ->identifier('throw.outsideBootstrap')
                ->build(),
        ];
    }

    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
