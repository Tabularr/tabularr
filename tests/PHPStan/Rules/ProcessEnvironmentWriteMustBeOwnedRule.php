<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags `putenv()` in `App\` outside the classes that own the process environment.
 *
 * The environment is inherited by every child and outlives the job that set it, because a
 * task worker drains many jobs on one process. It carries a child's identity, which the
 * owners publish and clear, and never a run's options or targets. A run's state travels
 * through its job row and `TaskRunOptions`.
 *
 * Entry-point code outside a namespace is not checked, because it runs once per process.
 *
 * @implements Rule<FuncCall>
 */
final class ProcessEnvironmentWriteMustBeOwnedRule implements Rule
{
    /**
     * @param list<string> $allowlistedClasses The owners, each with its reason in phpstan.neon.
     * @param list<string> $namespacePrefixes Namespaces the rule applies to.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
        private readonly array $namespacePrefixes = ['App\\'],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name || strtolower($scope->resolveName($node->name)) !== 'putenv') {
            return [];
        }

        $namespace = $scope->getNamespace();
        if ($namespace === null || !$this->inScope($namespace . '\\')) {
            return [];
        }

        $callerClass = $scope->getClassReflection()?->getName();
        if ($callerClass !== null && \in_array($callerClass, $this->allowlistedClasses, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'putenv() is reserved for the classes that own the process environment. '
                . 'A run\'s state travels through its job row and TaskRunOptions, because every '
                . 'child inherits the environment and a worker keeps it across jobs. '
                . 'See CODING_STANDARDS.md "The process environment".',
            )
                ->identifier('env.putenvOutsideOwner')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    private function inScope(string $namespace): bool
    {
        foreach ($this->namespacePrefixes as $prefix) {
            if (str_starts_with($namespace, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
