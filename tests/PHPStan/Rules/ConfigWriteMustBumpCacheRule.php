<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * For methods in configured cache-writer classes, flags any public method that
 * performs a config-persistence write but does not contain a {@code ->bump(}
 * call. Enforcing pitfall #3 (forgetting to bump after a config write, which
 * leaves every other FrankenPHP worker serving boot-frozen config until restart).
 *
 * A "write" is recognized by marker, not by semantics:
 *  - Database: `->executeWrite(`, `->upsertRaw(`, `->upsertJson(`.
 *  - File: `file_put_contents(`. Config.json is a persistence store too, and
 *    {@see \App\Config\Writing\ConfigJsonStore} is the single choke point for
 *    writing it. Without this marker its CONFIG_GLOBAL bump was unenforced: the
 *    class could be listed in `cacheWriterClasses` and the rule would still see
 *    no write, so a future edit could silently drop the bump.
 *
 * @implements Rule<ClassMethod>
 */
final class ConfigWriteMustBumpCacheRule implements Rule
{
    /**
     * Method-call markers that mean "this persisted something".
     *
     * @var list<string>
     */
    private const array WRITE_METHOD_MARKERS = ['executeWrite', 'upsertRaw', 'upsertJson'];

    /**
     * Function-call markers that mean "this persisted something".
     *
     * @var list<string>
     */
    private const array WRITE_FUNCTION_MARKERS = ['file_put_contents'];
    /**
     * @param string[] $cacheWriterClasses Fully-qualified class names that
     *                                     write config and must bump their
     *                                     cache namespace after each write.
     */
    public function __construct(
        private readonly array $cacheWriterClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof ClassMethod);

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return [];
        }

        if (!$this->isWriterClass($classReflection->getName())) {
            return [];
        }

        $body = $node->stmts;
        if ($body === null) {
            return [];
        }

        // Only public methods need the bump check. Private helpers operate
        // within a transaction context where bumps are placed at the caller level.
        if (!$node->isPublic()) {
            return [];
        }

        // Exclude utility / pass-through methods that are not config writes themselves.
        $methodName = $node->name->toString();
        if ($methodName === 'executeWrite') {
            return [];
        }

        $hasWrite = false;
        $hasBump = false;

        $this->scanNodes($body, $hasWrite, $hasBump);

        if ($hasWrite && !$hasBump) {
            return [
                RuleErrorBuilder::message(\sprintf(
                    'Method %s::%s() performs a config write but does not call ->bump() to invalidate its cache namespace. '
                    . 'Every config write in a cache-writer class must be paired with a VersionedCache::bump() call.',
                    $classReflection->getName(),
                    $node->name->toString(),
                ))
                    ->identifier('cache.configWriteMustBump')
                    ->line($node->getStartLine())
                    ->build(),
            ];
        }

        return [];
    }

    /**
     * @param Node[] $nodes
     */
    private function scanNodes(array $nodes, bool &$hasWrite, bool &$hasBump): void
    {
        foreach ($nodes as $child) {
            if ($hasWrite && $hasBump) {
                return;
            }

            // Detect ->bump( / ->bumpNamespace( calls, and the DB write markers.
            if ($child instanceof MethodCall && $child->name instanceof Identifier) {
                $calledMethod = $child->name->toString();
                if ($calledMethod === 'bump' || $calledMethod === 'bumpNamespace') {
                    $hasBump = true;
                    continue;
                }
                if (\in_array($calledMethod, self::WRITE_METHOD_MARKERS, true)) {
                    $hasWrite = true;
                    continue;
                }
            }

            // Detect the file write markers, e.g. file_put_contents(...). These are
            // plain function calls, so they never match the MethodCall branch above.
            if ($child instanceof FuncCall && $child->name instanceof Name) {
                if (\in_array($child->name->toString(), self::WRITE_FUNCTION_MARKERS, true)) {
                    $hasWrite = true;
                    continue;
                }
            }

            // Recurse into sub-nodes.
            foreach ($child->getSubNodeNames() as $subName) {
                $sub = $child->{$subName};
                if (\is_array($sub)) {
                    /** @var Node[] $sub */
                    $this->scanNodes($sub, $hasWrite, $hasBump);
                } elseif ($sub instanceof Node) {
                    $this->scanNodes([$sub], $hasWrite, $hasBump);
                }
            }
        }
    }

    private function isWriterClass(string $className): bool
    {
        foreach ($this->cacheWriterClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        return false;
    }
}
