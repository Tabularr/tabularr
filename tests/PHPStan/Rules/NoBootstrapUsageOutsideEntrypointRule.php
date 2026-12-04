<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a reference to the DI composition root, {@see \App\Kernel\Bootstrap}, inside a class.
 *
 * A class that names `Bootstrap` can pull services from the container at runtime, which hides
 * its dependencies. Every resolved name counts, whether a type hint, `new`, `instanceof`,
 * `::class`, a static call or a static property. Code outside any class is exempt, which covers
 * the entry points in `bin/` and `web/index.php` and every `use` line. The allowlist names the
 * classes that own the composition root.
 *
 * @implements Rule<FileNode>
 */
final class NoBootstrapUsageOutsideEntrypointRule implements Rule
{
    /** The enclosing class recorded for an anonymous class declared outside any class. */
    private const string ANONYMOUS_CLASS = 'class@anonymous';

    /**
     * @param string $bootstrapClass The composition root class.
     * @param list<string> $allowlistedClasses Classes that may name the composition root.
     */
    public function __construct(
        private readonly string $bootstrapClass = 'App\\Kernel\\Bootstrap',
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FileNode);

        $found = [];
        $this->collect($node->getNodes(), '', null, $found);

        $errors = [];
        $reportedLines = [];
        foreach ($found as [$class, $name]) {
            if (\in_array($class, $this->allowlistedClasses, true)) {
                continue;
            }
            $line = $name->getStartLine();
            if (isset($reportedLines[$line])) {
                continue;
            }
            $reportedLines[$line] = true;
            $errors[] = RuleErrorBuilder::message(\sprintf(
                'Reference to the Bootstrap composition root (%s) is not allowed inside a class. '
                . 'Bootstrap may only be used at application entry points (bin/*, web/index.php) and '
                . 'the web kernel — inject your dependencies via the constructor instead.',
                $this->bootstrapClass,
            ))
                ->identifier('di.bootstrapUsage')
                ->line($line)
                ->build();
        }

        return $errors;
    }

    /**
     * Collects each resolved name of the composition root written inside a class, with that class.
     *
     * The rule walks the file itself, because PHPStan does not hand a `Name` rule the class name
     * of a static call, a `new` or an `instanceof`. An anonymous class counts as the class that
     * declares it, and one declared outside any class still counts as a class.
     *
     * @param array<mixed> $nodes
     * @param list<array{0: string, 1: FullyQualified}> $found
     */
    private function collect(array $nodes, string $namespace, ?string $class, array &$found): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            $childNamespace = $namespace;
            $childClass = $class;
            if ($node instanceof Namespace_) {
                $childNamespace = $node->name?->toString() ?? '';
            } elseif ($node instanceof ClassLike) {
                $childClass = $node->name === null
                    ? $class ?? self::ANONYMOUS_CLASS
                    : ($namespace === '' ? '' : $namespace . '\\') . $node->name->toString();
            } elseif ($node instanceof FullyQualified && $class !== null
                && strcasecmp($node->toString(), $this->bootstrapClass) === 0) {
                $found[] = [$class, $node];
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->collect([$value], $childNamespace, $childClass, $found);
                } elseif (\is_array($value)) {
                    $this->collect($value, $childNamespace, $childClass, $found);
                }
            }
        }
    }
}
