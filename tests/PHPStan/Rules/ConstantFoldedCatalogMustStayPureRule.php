<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Property;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A class that memoizes a catalog into a `static ...Memo` property must stay a pure
 * fold over compile-time declarations.
 *
 * Why this rule exists
 *
 * {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog} and
 * {@see \App\MediaTable\Fields\MediaTableMetadata} build their catalogs from class constants
 * through name-based helpers, and hold the answer in a `private static ?array $…Memo`
 * for the life of the process. Under FrankenPHP worker mode "the life of the process"
 * spans thousands of requests by different users, so the memo is only correct while the
 * builder's answer cannot vary. Today it cannot: it reads nothing but its own constants.
 *
 * The failure mode this guards against is quiet and severe. Someone adds one
 * settings-driven label or one `$_GET`-aware default to a catalog method, the first
 * request through a worker bakes *its* answer in, and every later request served by that
 * worker silently gets the first request's catalog. Nothing throws, tests that boot a
 * fresh process all pass, and the symptom only appears in production under load.
 *
 * So the rule is deliberately blunt: declare a `…Memo` and the whole class is off-limits
 * to the request, the clock, the environment, the filesystem and randomness. If a
 * catalog genuinely needs one of those, it is no longer a constant fold and the memo
 * has to go (or move behind {@see \App\Core\Cache\VersionedCache}, which has real
 * invalidation).
 *
 * Note the complement: {@see NoInstanceConfigCacheRule} forbids *instance* caches on
 * services and repositories, whose contents come from config and the database. The two
 * rules cover the same hazard from opposite ends. That rule says "this data changes, so
 * do not hold it", this one says "you may hold it exactly as long as it cannot change".
 *
 * @implements Rule<Class_>
 */
final class ConstantFoldedCatalogMustStayPureRule implements Rule
{
    /** Suffix on a static property that declares the class to be a constant fold. */
    private const string MEMO_SUFFIX = 'Memo';

    /**
     * Superglobals: request state by definition, and the most direct way to poison a
     * process-lifetime memo with one caller's input.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_VARIABLES = [
        '_GET', '_POST', '_REQUEST', '_SERVER', '_ENV', '_COOKIE', '_SESSION', '_FILES', 'GLOBALS',
    ];

    /**
     * @param list<string> $forbiddenFunctions Functions whose result can differ between
     *        two calls in the same process. The environment, the clock, randomness, the
     *        filesystem.
     * @param list<string> $forbiddenClasses Classes whose static API reads runtime state
     *        (config, settings loaded from a store, the database).
     */
    public function __construct(
        private readonly array $forbiddenFunctions = [],
        private readonly array $forbiddenClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Class_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Class_);

        $memoProperty = $this->memoPropertyName($node);
        if ($memoProperty === null) {
            return [];
        }

        $className = $node->name === null ? 'anonymous class' : $node->name->toString();

        $errors = [];
        foreach ($this->impurities($node, $scope) as [$what, $line]) {
            $errors[] = RuleErrorBuilder::message(\sprintf(
                '%s memoizes into $%s but reads %s, which can differ between requests. '
                . 'A memo held for the life of the process is only correct while the value cannot change — '
                . 'under worker mode the first request would bake its answer in for every later one. '
                . 'Either keep the class a pure fold over its own constants, or drop the memo and cache '
                . 'through VersionedCache, which can be invalidated.',
                $className,
                $memoProperty,
                $what,
            ))
                ->identifier('catalog.memoMustStayPure')
                ->line($line)
                ->build();
        }

        return $errors;
    }

    /** The first `static …Memo` property declared by the class, or null if there is none. */
    private function memoPropertyName(Class_ $class): ?string
    {
        foreach ($class->stmts as $stmt) {
            if (!$stmt instanceof Property || !$stmt->isStatic()) {
                continue;
            }
            foreach ($stmt->props as $prop) {
                $name = $prop->name->toString();
                if (\str_ends_with($name, self::MEMO_SUFFIX)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * Every runtime-varying read in the class body, as `[description, line]`.
     *
     * @return list<array{string, int}>
     */
    private function impurities(Node $node, Scope $scope): array
    {
        $found = [];

        if ($node instanceof Variable && \is_string($node->name) && \in_array($node->name, self::FORBIDDEN_VARIABLES, true)) {
            $found[] = ['the superglobal $' . $node->name, $node->getStartLine()];
        }

        if ($node instanceof FuncCall && $node->name instanceof Name) {
            $function = \strtolower($scope->resolveName($node->name));
            if (\in_array($function, $this->forbiddenFunctions, true)) {
                $found[] = [$function . '()', $node->getStartLine()];
            }
        }

        if ($node instanceof StaticCall && $node->class instanceof Name) {
            $class = $scope->resolveName($node->class);
            if (\in_array($class, $this->forbiddenClasses, true)) {
                $found[] = [$class, $node->getStartLine()];
            }
        }

        foreach ($node->getSubNodeNames() as $subNodeName) {
            /** @var mixed $subNode */
            $subNode = $node->{$subNodeName};
            foreach (\is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof Node) {
                    foreach ($this->impurities($child, $scope) as $impurity) {
                        $found[] = $impurity;
                    }
                }
            }
        }

        return $found;
    }
}
