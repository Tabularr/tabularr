<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces the claim-at-mutation-time contract on file-mutating batch tasks.
 *
 * A task whose `#[Task]` attribute declares `mutatesFiles: true` (or omits the
 * flag. The runtime default is fail-closed true) and that implements its own
 * `processItem()` MUST call `claimFileForMutation()` somewhere in the class:
 * the per-file mutation lock is no longer taken by the framework up front (that
 * cost two write transactions per file even when nothing changed), so the task
 * itself is responsible for claiming at the exact point it has decided a change
 * WILL happen. A mutating task with no claim call would run its mutations
 * completely unserialized against concurrent workers.
 *
 * Out of scope by design:
 *  - non-mutating tasks (`mutatesFiles: false`). They never claim;
 *  - mutating tasks with NO `processItem()` of their own (the batch-level
 *    directory renamers working in `beforeBatch()`). The per-file claim never
 *    protected batch-level mutations, which run before the per-item loop;
 *  - abstract classes (the base class itself declares the default `processItem()`).
 *
 * The call may live in any method of the class (a private helper that mutates is
 * fine); the rule checks presence, the runtime warning in
 * `AbstractBatchProcessor::processBatch()` catches a call sitting on a branch
 * that never runs.
 *
 * @implements Rule<InClassNode>
 */
final class MutatingTaskMustClaimRule implements Rule
{
    private const string CLAIM_METHOD = 'claimFileForMutation';
    private const string PROCESS_ITEM_METHOD = 'processItem';

    public function __construct(
        private readonly string $baseProcessorClass,
        private readonly string $taskAttributeClass,
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof InClassNode);

        $classReflection = $node->getClassReflection();
        if ($classReflection->isAbstract()
            || !\in_array($this->baseProcessorClass, $classReflection->getParentClassesNames(), true)) {
            return [];
        }

        $classNode = $node->getOriginalNode();
        if (!$classNode instanceof Class_) {
            return [];
        }

        if (!$this->isMutatingTask($classNode, $scope)) {
            return [];
        }

        $processItem = $classNode->getMethod(self::PROCESS_ITEM_METHOD);
        if ($processItem === null) {
            // Batch-level mutators (beforeBatch directory renames). The per-file
            // claim never applied to them.
            return [];
        }

        $claimCall = (new NodeFinder())->findFirst(
            $classNode->stmts,
            static fn(Node $n): bool => $n instanceof MethodCall
                && $n->name instanceof Identifier
                && $n->name->toString() === self::CLAIM_METHOD,
        );
        if ($claimCall !== null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                '%s declares mutatesFiles: true and implements processItem() but never calls '
                . 'claimFileForMutation(). Claim the file at the exact point the task has decided '
                . 'a change WILL happen (right after the dry-run gate, before the first mutating '
                . 'operation) — without it the mutation runs unserialized against concurrent workers.',
                $classReflection->getName(),
            ))
                ->identifier('task.mutationClaimMissing')
                ->line($processItem->getStartLine())
                ->build(),
        ];
    }

    /**
     * Reads `mutatesFiles` off the class's task attribute AST. Fail-closed like
     * the runtime: an absent attribute or an absent flag counts as mutating; only
     * a literal `mutatesFiles: false` opts out.
     */
    private function isMutatingTask(Class_ $classNode, Scope $scope): bool
    {
        foreach ($classNode->attrGroups as $group) {
            foreach ($group->attrs as $attr) {
                if ($scope->resolveName($attr->name) !== $this->taskAttributeClass) {
                    continue;
                }
                foreach ($attr->args as $arg) {
                    if ($arg->name instanceof Identifier && $arg->name->toString() === 'mutatesFiles') {
                        return !($arg->value instanceof ConstFetch
                            && strtolower($arg->value->name->toString()) === 'false');
                    }
                }
                return true;
            }
        }

        return true;
    }
}
