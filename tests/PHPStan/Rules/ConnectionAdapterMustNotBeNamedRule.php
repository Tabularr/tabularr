<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Utils\PathNormalizer;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags code in `src/` outside `App\Connections` and `App\Kernel` that names a class of an
 * adapter folder, so a new connection type reaches every caller through a port.
 *
 * An adapter class is any class under `App\Connections\<Adapter>\`, and `App\Connections\Registry`
 * is not an adapter. An import, an `extends`, an `implements`, a type, a `new`, a static call, an
 * `instanceof` and a `::class` each name one. A `{@see}` in a docblock does not, because a comment
 * is no name. Each class is reported once per file, at its first name.
 *
 * {@see ALLOWLIST} names every file that still names an adapter class, with its reason and the
 * id of its row in CONNECTIONS.md "What a new type does not get". The rule's test fails on a
 * row whose file no longer has a hit.
 *
 * @implements Rule<FileNode>
 */
final class ConnectionAdapterMustNotBeNamedRule implements Rule
{
    /** The namespace every connection adapter folder sits in. */
    public const string CONNECTIONS_NAMESPACE = 'App\Connections';

    /** The child of the connections namespace that is no adapter. */
    public const string REGISTRY = 'Registry';

    /** @var list<string> namespaces whose code may name an adapter class */
    public const array EXEMPT_NAMESPACES = ['App\Connections', 'App\Kernel'];

    /**
     * Each file, relative to the repository root, that still names an adapter class.
     *
     * `retiredBy` lists the ids of the rows in CONNECTIONS.md "What a new type does not get"
     * that keep the file's hits.
     *
     * @var array<string, array{reason: string, retiredBy: list<string>}>
     */
    public const array ALLOWLIST = [];

    /** @var array<string, true> path relative to the root => true */
    private readonly array $allowedFiles;

    private readonly string $root;

    /**
     * @param array<string, array{reason: string, retiredBy: list<string>}> $allowlist
     * @param string|null $root The repository root, whose `src/` folder the rule checks.
     */
    public function __construct(array $allowlist = self::ALLOWLIST, ?string $root = null)
    {
        $this->allowedFiles = array_fill_keys(array_keys($allowlist), true);
        $root ??= \dirname(__DIR__, 3);
        $this->root = PathNormalizer::normalize(realpath($root) ?: $root);
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FileNode);

        $file = PathNormalizer::normalize($scope->getFile());
        if (SourceTree::relativePath($file, $this->root) === null || isset($this->allowedFiles[substr($file, \strlen($this->root) + 1)])) {
            return [];
        }

        $errors = [];
        $reported = [];
        $this->walk($node->getNodes(), $errors, $reported);

        return $errors;
    }

    /**
     * Collects the adapter classes these nodes name, skipping a namespace that is exempt.
     *
     * @param array<mixed> $nodes
     * @param list<IdentifierRuleError> $errors
     * @param array<string, true> $reported the classes already reported in this file
     */
    private function walk(array $nodes, array &$errors, array &$reported): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Namespace_ && $this->isExempt($node->name?->toString() ?? '')) {
                continue;
            }

            if ($node instanceof GroupUse) {
                foreach ($node->uses as $use) {
                    $this->report(Name::concat($node->prefix, $use->name)?->toString() ?? '', $use->getStartLine(), $errors, $reported);
                }
                continue;
            }
            if ($node instanceof Name) {
                $this->report($node->toString(), $node->getStartLine(), $errors, $reported);
                continue;
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->walk([$value], $errors, $reported);
                } elseif (\is_array($value)) {
                    $this->walk($value, $errors, $reported);
                }
            }
        }
    }

    /**
     * Adds an error for a class of an adapter folder the file has not named before.
     *
     * @param list<IdentifierRuleError> $errors
     * @param array<string, true> $reported
     */
    private function report(string $class, int $line, array &$errors, array &$reported): void
    {
        $adapter = self::adapterOf(ltrim($class, '\\'));
        if ($adapter === null || isset($reported[$class])) {
            return;
        }
        $reported[$class] = true;

        $errors[] = RuleErrorBuilder::message(\sprintf(
            '%s belongs to the %s adapter. Outside App\Connections and App\Kernel, reach an adapter through the port its module registers. See docs/CONNECTIONS.md "The ports".',
            ltrim($class, '\\'),
            $adapter,
        ))
            ->identifier('connections.adapterNamed')
            ->line($line)
            ->build();
    }

    /** The adapter folder a class sits in, or null for a class in no adapter folder. */
    private static function adapterOf(string $class): ?string
    {
        $prefix = self::CONNECTIONS_NAMESPACE . '\\';
        if (!str_starts_with($class, $prefix)) {
            return null;
        }
        $parts = explode('\\', substr($class, \strlen($prefix)));
        if (\count($parts) < 2 || $parts[0] === self::REGISTRY) {
            return null;
        }

        return $parts[0];
    }

    private function isExempt(string $namespace): bool
    {
        foreach (self::EXEMPT_NAMESPACES as $exempt) {
            if ($namespace === $exempt || str_starts_with($namespace, $exempt . '\\')) {
                return true;
            }
        }

        return false;
    }
}
