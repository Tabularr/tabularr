<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Net\AddressRedactor;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a warning or an error logged for input the same branch refuses, because each one is a
 * row on Events that nobody acts on.
 *
 * Two shapes are caught in the namespaces it is given. A logger call at `warning` or `error` in
 * a branch that returns a 4xx, and a `Result::invalidArgumentFailure()` at either level. A 401,
 * a 403, and a 429 are refused access rather than refused input, and keep the level they chose.
 * So does a line that carries a phrase of {@see AddressRedactor}, which fail2ban reads.
 *
 * @implements Rule<FunctionLike>
 */
final class RefusedInputMustLogAtNoticeRule implements Rule
{
    private const array REFUSED_ACCESS = [401, 403, 429];

    /** @param string[] $namespaces The namespace prefixes that answer a person or an API caller. */
    public function __construct(private readonly array $namespaces = []) {}

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FunctionLike);
        $stmts = $node->getStmts();
        // A closure and an arrow function are read with the method that holds them.
        if ($stmts === null || $node instanceof Expr || !$this->answersRequests($scope)) {
            return [];
        }

        $finder = new NodeFinder();
        $errors = [];
        foreach ($finder->findInstanceOf($stmts, StaticCall::class) as $call) {
            if ($this->isRefusalAboveNotice($call, $finder)) {
                $errors[] = $this->error('A refused value is returned above notice. Leave Result::invalidArgumentFailure() at its default level.', $call);
            }
        }

        $lists = [$stmts];
        foreach ($finder->find($stmts, static fn(Node $n): bool => isset($n->stmts) && is_array($n->stmts)) as $block) {
            $lists[] = $block->stmts ?? [];
        }
        foreach ($lists as $list) {
            foreach ($this->loudRefusals((array) $list, $finder) as $call) {
                $errors[] = $this->error('Input this branch refuses with a 4xx is logged above notice, which makes it a row on Events. Log it at notice.', $call);
            }
        }

        return $errors;
    }

    /**
     * The warning and error calls of one statement list that stand before a 4xx return of the
     * same list.
     *
     * @param array<mixed> $statements
     * @return list<MethodCall>
     */
    private function loudRefusals(array $statements, NodeFinder $finder): array
    {
        $loud = [];
        $refused = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Expression && $this->isLoudLogCall($statement->expr, $finder)) {
                $loud[] = $statement->expr;
                continue;
            }
            if ($statement instanceof Return_) {
                if ($statement->expr !== null && $this->refusesInput($statement->expr, $finder)) {
                    array_push($refused, ...$loud);
                }
                $loud = [];
            }
        }

        return $refused;
    }

    /** @phpstan-assert-if-true MethodCall $expr */
    private function isLoudLogCall(Expr $expr, NodeFinder $finder): bool
    {
        if (!$expr instanceof MethodCall || !$expr->name instanceof Identifier
            || !in_array($expr->name->toString(), ['warning', 'error'], true)) {
            return false;
        }
        $receiver = $expr->var;
        $name = match (true) {
            $receiver instanceof Expr\PropertyFetch && $receiver->name instanceof Identifier => $receiver->name->toString(),
            $receiver instanceof Expr\Variable && is_string($receiver->name) => $receiver->name,
            default => '',
        };
        if (!str_ends_with(strtolower($name), 'logger')) {
            return false;
        }

        return $finder->findFirst(
            $expr->args,
            static fn(Node $n): bool => $n instanceof ClassConstFetch && $n->class instanceof Name && $n->class->toString() === AddressRedactor::class,
        ) === null;
    }

    /** Whether an answer carries a 4xx status that refuses its input. */
    private function refusesInput(Expr $answer, NodeFinder $finder): bool
    {
        $statuses = [];
        foreach ($finder->findInstanceOf([$answer], Expr\CallLike::class) as $call) {
            $args = array_filter($call->getRawArgs(), static fn(Node $arg): bool => $arg instanceof Arg);
            foreach ($args as $arg) {
                if ($arg->value instanceof Int_ && $arg->value->value >= 400 && $arg->value->value < 600) {
                    $statuses[] = $arg->value->value;
                }
            }
            // ApiResponder::error() answers 400 when it is given no status.
            if ($call instanceof StaticCall && $call->class instanceof Name && $call->class->getLast() === 'ApiResponder'
                && $call->name instanceof Identifier && $call->name->toString() === 'error' && count($args) < 2) {
                $statuses[] = 400;
            }
        }

        return $statuses !== []
            && max($statuses) < 500
            && array_intersect($statuses, self::REFUSED_ACCESS) === [];
    }

    private function isRefusalAboveNotice(StaticCall $call, NodeFinder $finder): bool
    {
        if (!$call->class instanceof Name || $call->class->getLast() !== 'Result'
            || !$call->name instanceof Identifier || $call->name->toString() !== 'invalidArgumentFailure') {
            return false;
        }
        $level = $call->getArgs()[1] ?? null;

        return $level !== null && $finder->findFirst(
            [$level],
            static fn(Node $n): bool => $n instanceof ClassConstFetch && $n->name instanceof Identifier
                && in_array($n->name->toString(), ['Warning', 'Error'], true),
        ) !== null;
    }

    private function answersRequests(Scope $scope): bool
    {
        $namespace = $scope->getNamespace() ?? '';
        foreach ($this->namespaces as $prefix) {
            if ($namespace === $prefix || str_starts_with($namespace, $prefix . '\\')) {
                return true;
            }
        }

        return false;
    }

    private function error(string $message, Node $node): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier('tabularr.refusedInputLevel')
            ->line($node->getStartLine())
            ->build();
    }
}
