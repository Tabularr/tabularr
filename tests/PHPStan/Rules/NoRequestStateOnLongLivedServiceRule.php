<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use SplObjectStorage;

/**
 * Flags per-request or per-run state being latched onto an instance property.
 *
 * Production runs FrankenPHP worker mode: a handful of processes boot the container
 * once and then serve thousands of requests each. Every service the container hands out
 * is a singleton for the life of the process, and anything written onto `$this`
 * outlives the request that produced it. Write the current request's answer onto a
 * service and the first request through each worker bakes its answer in for every later
 * one, only under load, and differently per worker. `web/router.php` boots per request,
 * so a dev-server check will not show it.
 *
 * Two kinds of scoped thing are not treated alike. 73 sites hold a per-run singleton
 * because the house rules require it.
 *
 * Per-request objects ({@see \App\Web\Http\Request}) are built fresh per request and
 * die with it. Writing one onto `$this` is the bug. Both the object and any value read
 * off it are flagged.
 *
 * Per-run singletons (`RunOptions`, `TaskRunOptions`) are DI singletons designed to be
 * held. Tasks get `RunOptions` as `$this->runOptions` from `ProvidesCommonServices`;
 * anything else injects it. Latching a value read from one freezes run N's answer into
 * run N+1. Only `$this->dryRun = $options->isDryRun()` is flagged, never
 * `$this->options = $options`.
 *
 * A read of a request superglobal (`$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`,
 * `$_SERVER`, `$_FILES`, `$_SESSION`) is flagged on top of both.
 *
 * `$this->theme = $request->getTheme();` is how the rule is described, and almost never
 * how the code is written. The value arrives wrapped: `trim(…)`, `(string)(… ?? '')`, an
 * array literal, a ternary, a `?->`, a concatenation. A rule that only looks at the
 * top-level node sees a `string` and says nothing. Both sides are walked:
 *
 * Left: `ArrayDimFetch` chains are unwrapped, so `$this->seen[$id] = …` and
 * `$this->queue[] = …` are instance-property writes.
 * Right: the whole sub-tree is searched. Any sub-expression that is a per-request
 * object, and any `MethodCall` / `NullsafeMethodCall` / `PropertyFetch` /
 * `NullsafePropertyFetch` whose receiver is per-request or a per-run singleton, counts
 * wherever it sits.
 *
 * Closure and arrow-function bodies are pruned. A closure stored on a property does not
 * evaluate its body at assignment time; it captures a variable and runs later.
 *
 * The check is type-driven. It asks PHPStan what the expression is, so it does not care
 * what the property is called. It says nothing about ordinary constructor injection of
 * collaborators, and nothing about local variables.
 *
 * `public function __construct(private readonly Request $request)` declares and assigns
 * an instance property without an assignment node, so the expression walk cannot see
 * it. A promoted parameter whose declared type is a per-request type is reported on
 * its own. Per-run singletons are absent here: promoting one is the required shape.
 *
 * Not flagged: assignment to a `static` property or a `static` local
 * ({@see ConstantFoldedCatalogMustStayPureRule}), the per-request objects themselves,
 * and test code. A test double that snapshots `$_GET` is not a worker-lifetime service.
 *
 * `WebRuntimeBootstrapper::beginRequest()` rebuilds per-request template globals at
 * the top of every request.
 *
 * @implements Rule<Node>
 */
final class NoRequestStateOnLongLivedServiceRule implements Rule
{
    /**
     * @param string[] $perRequestTypes      Types built per request: neither the object nor a value off it may be held.
     * @param string[] $perRunSingletonTypes DI singletons holding per-run state: hold the object, never a value off it.
     * @param string[] $superglobals         Superglobal names (without `$`) that carry request input.
     * @param string[] $allowlistedClasses   Classes that legitimately hold per-request state.
     * @param string[] $allowlistedPrefixes  Namespace prefixes exempt from the check.
     */
    public function __construct(
        private readonly array $perRequestTypes = [],
        private readonly array $perRunSingletonTypes = [],
        private readonly array $superglobals = [],
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedPrefixes = [],
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $isAssignment = $node instanceof Assign || $node instanceof AssignOp;
        if (!$isAssignment && !$node instanceof Param) {
            return [];
        }

        $callerClass = $scope->getClassReflection()?->getName();
        if ($callerClass !== null && $this->isAllowlisted($callerClass)) {
            return [];
        }

        $source = $node instanceof Param
            ? $this->promotedPerRequestType($node)
            : $this->assignedScopedSource($node, $scope);

        if ($source === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Assigning %s to an instance property latches scoped state onto a container-lifetime '
                . 'object. The container is built once per process — under FrankenPHP worker mode it '
                . 'then serves thousands of requests, and a task worker drains many jobs — so the '
                . 'first request or run through the process would pin its answer for every later '
                . 'one, silently and only under load. Read the value where you use it (a local, a '
                . 'method argument, or a template global rebuilt in '
                . 'WebRuntimeBootstrapper::beginRequest()); hold the per-run options OBJECT and ask '
                . 'it live instead of freezing its answer. See AGENTS.md "Runtime shape" and '
                . 'CODING_STANDARDS.md "Caching & cross-worker invalidation" / '
                . '"Task options — three tiers, one owner".',
                $source,
            ))
                ->identifier('workerMode.requestStateLatched')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * The scoped thing an assignment freezes onto `$this`, or null when it freezes nothing.
     */
    private function assignedScopedSource(Assign|AssignOp $node, Scope $scope): ?string
    {
        if (!$this->writesAnInstanceProperty($node->var)) {
            return null;
        }

        $candidates = $this->searchableNodes($node->expr);

        // First pass. A VALUE frozen out of something scoped. Checked before the
        // object-identity pass because the receiver of such a read is itself a sub-node
        // here, and "a value read from Request" is the more accurate report.
        foreach ($candidates as $candidate) {
            $read = $this->valueReadFrom($candidate, $scope);
            if ($read !== null) {
                return $read;
            }
        }

        // Second pass. The per-request OBJECT itself, wherever it sits in the expression.
        foreach ($candidates as $candidate) {
            if (!$candidate instanceof Expr) {
                continue;
            }

            $type = $scope->getType($candidate);
            foreach ($this->perRequestTypes as $perRequestType) {
                if ((new ObjectType($perRequestType))->isSuperTypeOf($type)->yes()) {
                    return $perRequestType;
                }
            }
        }

        return null;
    }

    /**
     * A superglobal read, or a value taken off a per-request / per-run-singleton receiver.
     */
    private function valueReadFrom(Node $node, Scope $scope): ?string
    {
        if ($node instanceof Variable
            && \is_string($node->name)
            && \in_array($node->name, $this->superglobals, true)
        ) {
            return '$' . $node->name;
        }

        $receiver = match (true) {
            $node instanceof MethodCall,
            $node instanceof NullsafeMethodCall,
            $node instanceof PropertyFetch,
            $node instanceof NullsafePropertyFetch => $node->var,
            default => null,
        };
        if ($receiver === null) {
            return null;
        }

        $receiverType = $scope->getType($receiver);
        foreach ([...$this->perRequestTypes, ...$this->perRunSingletonTypes] as $scopedType) {
            if ((new ObjectType($scopedType))->isSuperTypeOf($receiverType)->yes()) {
                return 'a value read from ' . $scopedType;
            }
        }

        return null;
    }

    /**
     * Every node of the assigned expression except the bodies of closures and arrow
     * functions, which are deferred code rather than a value frozen at this line.
     *
     * @return list<Node>
     */
    private function searchableNodes(Expr $expr): array
    {
        $finder = new NodeFinder();

        /** @var SplObjectStorage<Node, null> $deferred */
        $deferred = new SplObjectStorage();
        foreach ($finder->find($expr, static fn(Node $n): bool => $n instanceof Closure || $n instanceof ArrowFunction) as $function) {
            foreach ($finder->find($function, static fn(Node $n): bool => true) as $inner) {
                $deferred->attach($inner);
            }
        }

        $nodes = [];
        foreach ($finder->find($expr, static fn(Node $n): bool => true) as $candidate) {
            if (!$deferred->contains($candidate)) {
                $nodes[] = $candidate;
            }
        }

        return $nodes;
    }

    /**
     * True for `$this->x`, `$this->x[$k]`, `$this->x[]` and deeper subscript chains.
     */
    private function writesAnInstanceProperty(Expr $target): bool
    {
        while ($target instanceof ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof PropertyFetch
            && $target->var instanceof Variable
            && $target->var->name === 'this';
    }

    /**
     * The per-request type a promoted constructor parameter declares, if any. Promotion
     * creates the property and the assignment at once, so no assignment node exists to walk.
     */
    private function promotedPerRequestType(Param $param): ?string
    {
        if ($param->flags === 0 || $param->type === null) {
            return null;
        }

        foreach ($this->declaredTypeNames($param->type) as $name) {
            if (\in_array($name, $this->perRequestTypes, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Flattens `Foo`, `?Foo`, `Foo|Bar` and `Foo&Bar` into the class names they mention.
     *
     * @return list<string>
     */
    private function declaredTypeNames(Node $type): array
    {
        if ($type instanceof Name) {
            return [$type->toString()];
        }

        if ($type instanceof NullableType) {
            return $this->declaredTypeNames($type->type);
        }

        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            $names = [];
            foreach ($type->types as $member) {
                $names = [...$names, ...$this->declaredTypeNames($member)];
            }

            return $names;
        }

        // Identifier (a builtin like `string`) and anything else carry no class name.
        return [];
    }

    private function isAllowlisted(string $className): bool
    {
        if (\in_array($className, $this->allowlistedClasses, true)) {
            return true;
        }

        foreach ($this->allowlistedPrefixes as $prefix) {
            if (str_starts_with($className, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
