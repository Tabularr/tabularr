<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags any class that injects {@see \App\Realtime\Mercure\MercureTransport}
 * via its constructor. Enforcing the "Publish through the thin MercurePublisher;
 * keep transport separate" rule from CODING_STANDARDS.
 *
 * `MercurePublisher` is the only API call sites should use.  It delegates
 * to `MercureTransport` (the only place that does JWT signing, loopback
 * resolution, cURL, and retry).  No other class may inject or call
 * `MercureTransport` directly.
 *
 * The only class permitted to inject `MercureTransport` is
 * `App\Realtime\Mercure\MercurePublisher` itself.
 *
 * @implements Rule<ClassMethod>
 */
final class NoDirectMercureTransportAccessRule implements Rule
{
    /**
     * @param string $transportClass Fully-qualified name of the transport
     *                               class that must not be injected directly.
     * @param string[] $allowlistedClasses Fully-qualified class names where
     *                                     injecting the transport is permitted
     *                                     (the publisher that wraps it).
     */
    public function __construct(
        private readonly string $transportClass = 'App\\Realtime\\Mercure\\MercureTransport',
        private readonly array  $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassMethod);

        // Only inspect constructors.
        if ($node->name->toString() !== '__construct') {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        $errors = [];

        foreach ($node->getParams() as $param) {
            $paramType = $param->type;

            if (!$paramType instanceof Name) {
                continue;
            }

            $resolvedName = $scope->resolveName($paramType);

            if ($resolvedName === $this->transportClass) {
                $errors[] = RuleErrorBuilder::message(\sprintf(
                    'Constructor injects MercureTransport ($%s) — bypassing the MercurePublisher API. '
                    . 'Inject MercurePublisher instead; MercureTransport is an internal '
                    . 'implementation detail that only MercurePublisher should touch.',
                    // @phpstan-ignore property.notFound, argument.type
                    $param->var->name,
                ))
                    ->identifier('mercure.directTransportAccess')
                    ->line($node->getStartLine())
                    ->build();
            }
        }

        return $errors;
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
