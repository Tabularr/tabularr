<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Holds a user task to the file-report contract: every result it returns says in words
 * what happened to the file. docs/TASK_FILE_REPORTS.md "The contract" states the contract per
 * result type, and CODING_STANDARDS "File reports" the wording.
 *
 * It checks each class under the task namespaces that extends the batch processor, the
 * abstract bases included, for six shapes that reach the task monitor without a reason:
 *
 * - `noOp`: `Result::noOp()`, which the monitor shows as a bare "No change". The task
 *   returns `ItemResult::unchanged()` with the reason.
 * - `dryRunNoOp`: `Result::dryRunNoOp()`, which carries no report. A dry run returns a
 *   would-change `ProcessOutcome` with the report a real run would write.
 * - `outcomeWithoutReport`: a `ProcessOutcome` named constructor not followed by
 *   `withReport()`, or a `ProcessOutcomeBuilder` built without `report()`.
 * - `bareSuccess`: `return Result::success()` from `processItem()`, which the engine
 *   records as an evaluated file with no report.
 * - `passthrough`: `if ($r->isFailure()) { return $r; }` and its no-op siblings, which
 *   hand a shared service's log message to the monitor as the cause. The task wraps it in
 *   its own cause with `->withCause($r)`. A claim from `claimFileForMutation()`, or a
 *   second claim from `getFileMutationClaim()->acquire()`, is exempt, because the engine
 *   words its refusals. So is a Result from one of the task's own
 *   methods, because this rule checks that method's returns where they are made.
 * - `failureCause`: a failure whose first line is not fixed text. A path, an id or a
 *   tool's message goes on a later line or into `withCause()`, so the failures box can
 *   group files by cause.
 *
 * The allowlist maps a class to the checks it does not pass yet, and shrinks as tasks
 * adopt. A class that passes a listed check fails the build, so an entry cannot outlive
 * the code it excused.
 *
 * @implements Rule<InClassNode>
 */
final class TaskResultMustCarryReportRule implements Rule
{
    public const string NO_OP = 'noOp';
    public const string DRY_RUN_NO_OP = 'dryRunNoOp';
    public const string OUTCOME_WITHOUT_REPORT = 'outcomeWithoutReport';
    public const string BARE_SUCCESS = 'bareSuccess';
    public const string PASSTHROUGH = 'passthrough';
    public const string FAILURE_CAUSE = 'failureCause';

    /** The `ProcessOutcome` constructors that already carry a report. */
    private const array REPORTING_CONSTRUCTORS = ['unchanged', 'deferredFor'];

    /** The methods whose Results describe the run rather than one file. */
    private const array RUN_LEVEL_METHODS = ['prepareDiscovery'];

    /** The `Result` checks whose true branch a passthrough returns. */
    private const array FAILURE_CHECKS = ['isFailure', 'isFailureOrNoOp', 'isNoOp', 'isSuccessOrNoOp'];

    /**
     * @param list<string> $taskNamespacePrefixes
     * @param array<string, list<string>> $allowlist class => checks it does not pass yet
     */
    public function __construct(
        private readonly string $baseProcessorClass,
        private readonly array  $taskNamespacePrefixes,
        private readonly string $resultClass,
        private readonly string $outcomeClass,
        private readonly string $builderClass,
        private readonly array  $allowlist = [],
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof InClassNode);

        $class = $node->getClassReflection();
        $inTasks = array_filter($this->taskNamespacePrefixes, static fn(string $prefix): bool => str_starts_with($class->getName(), $prefix));
        if ($inTasks === [] || !\in_array($this->baseProcessorClass, $class->getParentClassesNames(), true)) {
            return [];
        }

        $found = [];
        $ownMethods = array_map(static fn(ClassMethod $m): string => $m->name->toLowerString(), $node->getOriginalNode()->getMethods());
        foreach ($node->getOriginalNode()->getMethods() as $method) {
            if (\in_array($method->name->toString(), self::RUN_LEVEL_METHODS, true)) {
                continue;
            }
            foreach ($this->findIn($method, $ownMethods) as [$check, $line, $detail]) {
                $found[] = [$check, $line, $detail];
            }
        }

        $allowed = $this->allowlist[$class->getName()] ?? [];
        $errors = [];
        $seen = [];
        foreach ($found as [$check, $line, $detail]) {
            $seen[$check] = true;
            if (\in_array($check, $allowed, true)) {
                continue;
            }
            $errors[] = $this->error($class->getName(), $check, $line, $detail);
        }
        foreach ($allowed as $check) {
            if (!isset($seen[$check])) {
                $errors[] = RuleErrorBuilder::message(\sprintf(
                    '%s is allowlisted for %s in phpstan.neon but no longer has one. Remove the entry.',
                    $class->getName(),
                    $check,
                ))->identifier('taskReport.staleAllowlist')->line($node->getOriginalNode()->getStartLine())->build();
            }
        }

        return $errors;
    }

    /**
     * @param list<string> $ownMethods the lowercased names of the methods the class declares
     * @return list<array{string, int, string}>
     */
    private function findIn(ClassMethod $method, array $ownMethods): array
    {
        $stmts = $method->stmts ?? [];
        $finder = new NodeFinder();
        $found = [];

        $reported = [];
        foreach ($finder->findInstanceOf($stmts, MethodCall::class) as $call) {
            if ($this->isNamed($call->name, 'withReport')) {
                for ($inner = $call->var; $inner instanceof MethodCall; $inner = $inner->var) {
                    $reported[spl_object_id($inner)] = true;
                }
                $reported[spl_object_id($inner)] = true;
            }
        }

        foreach ($finder->findInstanceOf($stmts, StaticCall::class) as $call) {
            $target = $call->class instanceof Name ? $call->class->toString() : '';
            $name = $call->name instanceof Identifier ? $call->name->toString() : '';
            if ($target === $this->resultClass) {
                if ($name === 'noOp') {
                    $found[] = [self::NO_OP, $call->getStartLine(), ''];
                } elseif ($name === 'dryRunNoOp') {
                    $found[] = [self::DRY_RUN_NO_OP, $call->getStartLine(), ''];
                } elseif (($name === 'failure' || str_ends_with($name, 'Failure')) && !$this->hasFixedFirstLine($call->getArgs()[0]->value ?? null)) {
                    $found[] = [self::FAILURE_CAUSE, $call->getStartLine(), $name];
                }
            } elseif ($target === $this->outcomeClass
                && !\in_array($name, self::REPORTING_CONSTRUCTORS, true)
                && !isset($reported[spl_object_id($call)])) {
                $found[] = [self::OUTCOME_WITHOUT_REPORT, $call->getStartLine(), 'ProcessOutcome::' . $name . '()'];
            }
        }

        foreach ($finder->findInstanceOf($stmts, MethodCall::class) as $call) {
            if ($this->isNamed($call->name, 'build') && !$this->builderReports($call, $stmts)) {
                $found[] = [self::OUTCOME_WITHOUT_REPORT, $call->getStartLine(), 'ProcessOutcomeBuilder'];
            }
        }

        if ($method->name->toString() === 'processItem') {
            foreach ($finder->findInstanceOf($stmts, Return_::class) as $return) {
                $expr = $return->expr;
                if ($expr instanceof MethodCall && $this->isNamed($expr->name, 'withCategory')) {
                    $expr = $expr->var;
                }
                if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->class->toString() === $this->resultClass
                    && $this->isNamed($expr->name, 'success')) {
                    $found[] = [self::BARE_SUCCESS, $return->getStartLine(), ''];
                }
            }
        }

        $exempt = $this->claimVariables($stmts) + $this->ownResultVariables($stmts, $ownMethods);
        foreach ($finder->findInstanceOf($stmts, If_::class) as $if) {
            $returned = $this->passedThrough($if);
            if ($returned !== null && !isset($exempt[$returned])) {
                $found[] = [self::PASSTHROUGH, $if->getStartLine(), '$' . $returned];
            }
        }

        return $found;
    }

    /**
     * The variable an `if` returns unchanged when the condition checks that variable for a
     * failure or a no-op, or null for any other `if`.
     */
    private function passedThrough(If_ $if): ?string
    {
        foreach ($if->stmts as $stmt) {
            $returned = $stmt instanceof Return_ ? $stmt->expr : null;
            if (!$returned instanceof Variable || !\is_string($returned->name)) {
                continue;
            }
            $name = $returned->name;
            $check = (new NodeFinder())->findFirst([$if->cond], fn(Node $n): bool => $n instanceof MethodCall
                && $n->var instanceof Variable
                && $n->var->name === $name
                && $n->name instanceof Identifier
                && \in_array($n->name->toString(), self::FAILURE_CHECKS, true));
            if ($check !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The variables assigned from `claimFileForMutation()`, or from `acquire()` on the claim
     * `getFileMutationClaim()` returns, whose refusals the engine words.
     *
     * @param array<Node> $stmts
     * @return array<string, true>
     */
    private function claimVariables(array $stmts): array
    {
        /** @var list<array{string, Expr}> $assigns */
        $assigns = [];
        foreach ((new NodeFinder())->findInstanceOf($stmts, Assign::class) as $assign) {
            if ($assign->var instanceof Variable && \is_string($assign->var->name)) {
                $assigns[] = [$assign->var->name, $assign->expr];
            }
        }
        $claimObjects = [];
        foreach ($assigns as [$name, $expr]) {
            if ($this->contains($expr, fn(Node $n): bool => $n instanceof MethodCall && $this->isNamed($n->name, 'getFileMutationClaim'))) {
                $claimObjects[$name] = true;
            }
        }

        $names = [];
        foreach ($assigns as [$name, $expr]) {
            $claim = $this->contains($expr, fn(Node $n): bool => $n instanceof MethodCall
                && ($this->isNamed($n->name, 'claimFileForMutation')
                    || ($this->isNamed($n->name, 'acquire') && $n->var instanceof Variable && \is_string($n->var->name) && isset($claimObjects[$n->var->name]))));
            if ($claim) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /** @param callable(Node): bool $match */
    private function contains(Expr $expr, callable $match): bool
    {
        return (new NodeFinder())->findFirst([$expr], $match) !== null;
    }

    /**
     * The variables assigned only from the class's own methods, through `log()` and
     * `withCategory()` and either branch of a ternary.
     *
     * @param array<Node> $stmts
     * @param list<string> $ownMethods
     * @return array<string, true>
     */
    private function ownResultVariables(array $stmts, array $ownMethods): array
    {
        $own = [];
        $other = [];
        foreach ((new NodeFinder())->findInstanceOf($stmts, Assign::class) as $assign) {
            if (!$assign->var instanceof Variable || !\is_string($assign->var->name)) {
                continue;
            }
            if ($this->callsOwnMethod($assign->expr, $ownMethods)) {
                $own[$assign->var->name] = true;
            } else {
                $other[$assign->var->name] = true;
            }
        }

        return array_diff_key($own, $other);
    }

    /** @param list<string> $ownMethods */
    private function callsOwnMethod(Expr $expr, array $ownMethods): bool
    {
        if ($expr instanceof Ternary) {
            return $expr->if !== null && $this->callsOwnMethod($expr->if, $ownMethods) && $this->callsOwnMethod($expr->else, $ownMethods);
        }
        while ($expr instanceof MethodCall && ($this->isNamed($expr->name, 'log') || $this->isNamed($expr->name, 'withCategory'))) {
            $expr = $expr->var;
        }

        return $expr instanceof MethodCall
            && $expr->var instanceof Variable && $expr->var->name === 'this'
            && $expr->name instanceof Identifier
            && \in_array($expr->name->toLowerString(), $ownMethods, true);
    }

    /**
     * Whether a `build()` call's builder had `report()` called on it: in the same chain, or
     * on the variable the chain starts from anywhere in the method. A `build()` on anything
     * other than a `ProcessOutcomeBuilder` passes.
     *
     * @param array<Node> $stmts
     */
    private function builderReports(MethodCall $build, array $stmts): bool
    {
        $root = $build->var;
        while ($root instanceof MethodCall) {
            if ($this->isNamed($root->name, 'report')) {
                return true;
            }
            $root = $root->var;
        }
        if ($root instanceof New_) {
            return !($root->class instanceof Name && $root->class->toString() === $this->builderClass);
        }
        if (!$root instanceof Variable || !\is_string($root->name)) {
            return true;
        }
        $variable = $root->name;
        $isBuilder = (new NodeFinder())->findFirst($stmts, fn(Node $n): bool => $n instanceof Assign
            && $n->var instanceof Variable && $n->var->name === $variable
            && $n->expr instanceof New_ && $n->expr->class instanceof Name
            && $n->expr->class->toString() === $this->builderClass);
        if ($isBuilder === null) {
            return true;
        }

        return (new NodeFinder())->findFirst($stmts, function (Node $n) use ($variable): bool {
            if (!$n instanceof MethodCall || !$this->isNamed($n->name, 'report')) {
                return false;
            }
            $inner = $n->var;
            while ($inner instanceof MethodCall) {
                $inner = $inner->var;
            }

            return $inner instanceof Variable && $inner->name === $variable;
        }) !== null;
    }

    /**
     * Whether a failure message's first line is fixed text: a literal, a constant, or a
     * concatenation whose parts up to the first line break are literals or constants. A name the
     * text marks through `NameMark::fromStars()` or `NameMark::of()` is read as the text it marks.
     */
    private function hasFixedFirstLine(?Expr $message): bool
    {
        if ($message === null) {
            return true;
        }
        foreach ($this->concatParts($message) as $part) {
            if ($part instanceof String_) {
                if (str_contains($part->value, "\n")) {
                    return true;
                }
                continue;
            }
            if ($part instanceof ClassConstFetch) {
                continue;
            }

            return false;
        }

        return true;
    }

    /** @return list<Expr> */
    private function concatParts(Expr $expr): array
    {
        if ($expr instanceof Concat) {
            return [...$this->concatParts($expr->left), ...$this->concatParts($expr->right)];
        }
        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->class->toString() === 'App\\Core\\Utils\\NameMark'
            && ($this->isNamed($expr->name, 'fromStars') || $this->isNamed($expr->name, 'of'))
            && \count($expr->args) === 1 && $expr->args[0] instanceof Node\Arg) {
            return $this->concatParts($expr->args[0]->value);
        }

        return [$expr];
    }

    private function isNamed(Node $name, string $expected): bool
    {
        return $name instanceof Identifier && $name->toString() === $expected;
    }

    private function error(string $class, string $check, int $line, string $detail): IdentifierRuleError
    {
        $message = match ($check) {
            self::NO_OP => '%s returns Result::noOp(), which the task monitor shows as "No change" with no reason. Return ItemResult::unchanged() with the report that says why.',
            self::DRY_RUN_NO_OP => '%s returns Result::dryRunNoOp(), which carries no report. Return a would-change ProcessOutcome with the report a real run would write.',
            self::OUTCOME_WITHOUT_REPORT => '%s builds a ' . $detail . ' with no report. Attach the FileReport that says what happened to the file.',
            self::BARE_SUCCESS => '%s returns a bare Result::success() from processItem(), which records the file with no report. Return a ProcessOutcome with its report.',
            self::PASSTHROUGH => '%s returns ' . $detail . ' unchanged after a failure or no-op check, so a shared service words the monitor\'s reason. Wrap it in the task\'s own cause with ->withCause(), or return ItemResult::unchanged().',
            default => '%s builds a Result::' . $detail . '() whose first line is not fixed text. Put the cause first and the path, id or tool message on a later line or in ->withCause().',
        };

        return RuleErrorBuilder::message(\sprintf($message, $class))
            ->identifier('taskReport.' . $check)
            ->line($line)
            ->build();
    }
}
