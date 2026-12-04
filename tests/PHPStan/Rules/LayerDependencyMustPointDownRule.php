<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a name in `App\` that points at a layer above the one it is written in.
 *
 * Each namespace under `App\` belongs to one of {@see LAYERS}, lowest first. Code may name
 * its own layer and every layer below it. An isolated layer's namespaces may not name each
 * other either, so one adapter never reaches into another. A namespace with no layer is an
 * error, so a new namespace gets a place in the table when it is created.
 *
 * Two exceptions are data. A {@see VOCABULARY} type imports nothing from `App\` and any layer
 * may name it. An {@see ALLOWED_EDGES} entry allows one class to name one class above it, and
 * says why. The layers and the exceptions are documented in CODING_STANDARDS.md "Layers".
 *
 * Every resolved name counts, whether a type hint, `new`, `::class`, a static call, a catch
 * type or an attribute. A `use` line is not a resolved name, so an import nothing uses is not
 * reported.
 *
 * @implements Rule<FileNode>
 */
final class LayerDependencyMustPointDownRule implements Rule
{
    /**
     * The layers of `App\`, lowest first. The longest namespace that contains a class decides
     * its layer, so `App\Library\Watch` sits above the rest of `App\Library`.
     *
     * A row ending in `\*` is a wildcard: each direct child of that namespace is its own unit
     * in the row's layer. An explicit row beats the wildcard at equal length, so
     * `App\Connections\Registry` is Foundation while every other child of `App\Connections`
     * is an adapter.
     *
     * @var list<array{name: string, namespaces: list<string>, isolated: bool}>
     */
    public const array LAYERS = [
        ['name' => 'foundation', 'isolated' => false, 'namespaces' => ['App\Core', 'App\Config', 'App\Connections\Registry']],
        ['name' => 'platform', 'isolated' => false, 'namespaces' => [
            'App\Realtime', 'App\Notifications', 'App\Auth', 'App\Tools', 'App\Updates', 'App\ImageCache',
        ]],
        ['name' => 'domain', 'isolated' => false, 'namespaces' => [
            'App\Library', 'App\MediaInfo', 'App\MediaProcessing', 'App\MediaManager',
            'App\MediaServer', 'App\MediaTable', 'App\Streaming', 'App\MetadataProvider', 'App\Nfo',
        ]],
        ['name' => 'adapter', 'isolated' => true, 'namespaces' => ['App\Connections\*']],
        ['name' => 'application', 'isolated' => false, 'namespaces' => [
            'App\Tasks', 'App\Scheduling', 'App\Backup', 'App\Library\Watch',
        ]],
        ['name' => 'delivery', 'isolated' => false, 'namespaces' => ['App\Web']],
        ['name' => 'composition', 'isolated' => false, 'namespaces' => ['App\Kernel']],
    ];

    /**
     * Types any layer may name. Each is a list of names with no import from `App\`, which
     * this rule enforces on the type itself.
     *
     * @var list<string>
     */
    public const array VOCABULARY = [];

    /**
     * One class that may name one class above its layer, and the reason.
     *
     * @var list<array{from: string, to: string, reason: string}>
     */
    public const array ALLOWED_EDGES = [
        [
            'from' => \App\Web\WebKernel::class,
            // A string, because NoBootstrapUsageOutsideEntrypointRule reports `Bootstrap::class`.
            'to' => 'App\Kernel\Bootstrap',
            'reason' => 'WebKernel is the web entry point\'s composition root, which NoBootstrapUsageOutsideEntrypointRule also allows.',
        ],
    ];

    /** @var array<string, array{index: int, name: string, isolated: bool}> namespace => layer */
    private readonly array $namespaceLayers;

    /** @var array<string, array{index: int, name: string, isolated: bool}> wildcard parent namespace => layer */
    private readonly array $wildcardLayers;

    /** @var array<string, true> */
    private readonly array $vocabularySet;

    /** @var array<string, true> "from>to" pairs */
    private readonly array $allowedPairs;

    /**
     * @param list<array{name: string, namespaces: list<string>, isolated: bool}> $layers
     * @param list<string> $vocabulary
     * @param list<array{from: string, to: string, reason: string}> $allowedEdges
     */
    public function __construct(
        array $layers = self::LAYERS,
        array $vocabulary = self::VOCABULARY,
        array $allowedEdges = self::ALLOWED_EDGES,
    ) {
        $namespaceLayers = [];
        $wildcardLayers = [];
        foreach ($layers as $index => $layer) {
            foreach ($layer['namespaces'] as $namespace) {
                $entry = ['index' => $index, 'name' => $layer['name'], 'isolated' => $layer['isolated']];
                if (str_ends_with($namespace, '\*')) {
                    $wildcardLayers[substr($namespace, 0, -2)] = $entry;
                } else {
                    $namespaceLayers[$namespace] = $entry;
                }
            }
        }
        $this->namespaceLayers = $namespaceLayers;
        $this->wildcardLayers = $wildcardLayers;
        $this->vocabularySet = array_fill_keys($vocabulary, true);

        $allowedPairs = [];
        foreach ($allowedEdges as $edge) {
            $allowedPairs[$edge['from'] . '>' . $edge['to']] = true;
        }
        $this->allowedPairs = $allowedPairs;
    }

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
        $reported = [];
        foreach ($found as [$sourceNamespace, $sourceClass, $name]) {
            $error = $this->check($sourceNamespace, $sourceClass, $name);
            if ($error === null) {
                continue;
            }
            $key = $name->getStartLine() . '|' . $error->getMessage();
            if (!isset($reported[$key])) {
                $reported[$key] = true;
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * Collects every resolved name with the namespace and the named class it is written in.
     *
     * The rule walks the file itself, because PHPStan does not hand a rule the class name of
     * a static method call. An anonymous class counts as the class that declares it.
     *
     * @param array<mixed> $nodes
     * @param list<array{0: string, 1: string|null, 2: FullyQualified}> $found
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
            } elseif ($node instanceof ClassLike && $node->name !== null) {
                $childClass = ($namespace === '' ? '' : $namespace . '\\') . $node->name->toString();
            } elseif ($node instanceof FullyQualified) {
                $found[] = [$namespace, $class, $node];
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

    /** The error for one resolved name, or null when its layer allows it. */
    private function check(string $sourceNamespace, ?string $sourceClass, FullyQualified $node): ?IdentifierRuleError
    {
        $referenced = $node->toString();
        if (!str_starts_with($referenced, 'App\\') || !str_starts_with($sourceNamespace . '\\', 'App\\')) {
            return null;
        }

        if ($sourceClass !== null && isset($this->vocabularySet[$sourceClass]) && $referenced !== $sourceClass) {
            return $this->error(
                \sprintf('%s is a layer vocabulary type, so it may not name %s. Any layer may name it only because it imports nothing from App.', $sourceClass, $referenced),
                'layering.vocabularyImports',
                $node,
            );
        }

        if (isset($this->vocabularySet[$referenced])) {
            return null;
        }

        [$sourceUnit, $sourceLayer] = $this->layerOf($sourceNamespace);
        [$targetUnit, $targetLayer] = $this->layerOf(substr($referenced, 0, (int) strrpos($referenced, '\\')));

        if ($sourceLayer === null || $targetLayer === null) {
            return $this->error(
                \sprintf(
                    '%s is in no layer. Add its namespace to LayerDependencyMustPointDownRule::LAYERS and to CODING_STANDARDS.md "Layers".',
                    $sourceLayer === null ? $sourceNamespace : $referenced,
                ),
                'layering.unassigned',
                $node,
            );
        }

        if ($sourceUnit === $targetUnit || $targetLayer['index'] < $sourceLayer['index']) {
            return null;
        }

        if ($targetLayer['index'] === $sourceLayer['index'] && !$targetLayer['isolated']) {
            return null;
        }

        if ($sourceClass !== null && isset($this->allowedPairs[$sourceClass . '>' . $referenced])) {
            return null;
        }

        $who = $sourceClass ?? $sourceNamespace;
        $message = $targetLayer['index'] === $sourceLayer['index']
            ? \sprintf(
                '%s references %s, but %s and %s are %s namespaces, which do not depend on each other. Move the shared piece to a lower layer.',
                $who,
                $referenced,
                $sourceUnit,
                $targetUnit,
                $sourceLayer['name'],
            )
            : \sprintf(
                '%s references %s, but the %s layer (%s) may not depend on the %s layer (%s). Move the shared piece down, or declare a port in %s that %s implements. See CODING_STANDARDS.md "Layers".',
                $who,
                $referenced,
                $sourceLayer['name'],
                $sourceUnit,
                $targetLayer['name'],
                $targetUnit,
                $sourceUnit,
                $targetUnit,
            );

        return $this->error($message, 'layering.dependsUpward', $node);
    }

    /**
     * The longest configured namespace that contains $namespace, and its layer.
     *
     * A wildcard row contributes the direct child that contains $namespace as its unit, and
     * it loses to an explicit row of the same length.
     *
     * @return array{0: string, 1: array{index: int, name: string, isolated: bool}|null}
     */
    private function layerOf(string $namespace): array
    {
        $bestUnit = '';
        $bestLayer = null;
        foreach ($this->namespaceLayers as $unit => $layer) {
            if (($namespace === $unit || str_starts_with($namespace, $unit . '\\')) && \strlen($unit) > \strlen($bestUnit)) {
                $bestUnit = $unit;
                $bestLayer = $layer;
            }
        }
        foreach ($this->wildcardLayers as $parent => $layer) {
            if (!str_starts_with($namespace, $parent . '\\')) {
                continue;
            }
            $unit = $parent . '\\' . explode('\\', substr($namespace, \strlen($parent) + 1), 2)[0];
            if (\strlen($unit) > \strlen($bestUnit)) {
                $bestUnit = $unit;
                $bestLayer = $layer;
            }
        }

        return [$bestUnit, $bestLayer];
    }

    private function error(string $message, string $identifier, FullyQualified $node): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier($identifier)
            ->line($node->getStartLine())
            ->build();
    }
}
