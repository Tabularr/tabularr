<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Connections\Registry\ConnectionModule;
use App\Core\Utils\PathNormalizer;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags code in `src/` that names a connection type, so a new type needs no edit outside its adapter.
 *
 * A connection type is any type a module in `ConnectionsDefinitions::MODULES` declares, so a
 * new type is covered without editing this rule. Two forms are reported:
 *
 * - a string literal whose whole value is a type, such as `'plex'`, wherever it stands,
 *   which covers `MediaServerService::from('plex')`,
 * - a call of `ServarrTypeMeta::forType()`.
 *
 * The adapters are exempt, each being the namespace of a module, and so are the migration
 * steps, which describe the schema at their own version. {@see ALLOWLIST} names every other
 * file that still names a type, with its reason and the id of its row in CONNECTIONS.md "What
 * a new type does not get". The rule's test fails on a row whose file no longer has a hit.
 *
 * @implements Rule<FileNode>
 */
final class ConnectionTypeMustNotBeSwitchedOnRule implements Rule
{
    /** The Servarr wire facts, whose `forType()` outside the adapter reads one type's vocabulary. */
    public const string SERVARR_TYPE_META = 'App\Connections\Servarr\Models\ServarrTypeMeta';

    /** @var list<string> namespaces exempt besides the adapters */
    public const array EXEMPT_NAMESPACES = ['App\Core\Database\Migration\Steps'];

    /**
     * Each file, relative to the repository root, that still names a connection type.
     *
     * `retiredBy` lists the ids of the rows in CONNECTIONS.md "What a new type does not get"
     * that keep the file's hits.
     *
     * @var array<string, array{reason: string, retiredBy: list<string>}>
     */
    public const array ALLOWLIST = [
        'src/MediaProcessing/Subtitles/Checks/NewSubtitleSource.php' => [
            'reason' => 'New Subtitles stores Bazarr as the source of a subtitle it downloaded, in media_new_subtitles.source_kind.',
            'retiredBy' => ['T17'],
        ],
        'src/Tasks/Triggers/Trigger.php' => [
            'reason' => 'A trigger stores Bazarr\'s webhook as its source, in triggers.source and in the runs it starts.',
            'retiredBy' => ['T17'],
        ],
        'src/Web/Controllers/SettingsController.php' => [
            'reason' => 'The version tag settings read Sonarr\'s and Radarr\'s filename layouts.',
            'retiredBy' => ['T14'],
        ],
        'src/Web/Presenters/VersionTagSettingsPresenter.php' => [
            'reason' => 'Version tag settings know Sonarr\'s and Radarr\'s filename layouts.',
            'retiredBy' => ['T14'],
        ],
    ];

    /** @var array<string, true> */
    private readonly array $types;

    /** @var list<string> */
    private readonly array $exemptNamespaces;

    /** @var array<string, true> path relative to the root => true */
    private readonly array $allowedFiles;

    private readonly string $root;

    /**
     * @param list<class-string<ConnectionModule>> $modules
     * @param array<string, array{reason: string, retiredBy: list<string>}> $allowlist
     * @param string|null $root The repository root, whose `src/` folder the rule checks.
     */
    public function __construct(
        array $modules = ConnectionsDefinitions::MODULES,
        array $allowlist = self::ALLOWLIST,
        ?string $root = null,
    ) {
        $types = [];
        $exempt = self::EXEMPT_NAMESPACES;
        foreach ($modules as $module) {
            foreach ($module::descriptors() as $descriptor) {
                $types[$descriptor->type] = true;
            }
            $exempt[] = substr($module, 0, (int) strrpos($module, '\\'));
        }
        $this->types = $types;
        $this->exemptNamespaces = $exempt;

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
        $this->walk($node->getNodes(), $errors);

        return $errors;
    }

    /**
     * Collects the hits in these nodes, skipping a namespace that is exempt.
     *
     * The rule walks the file itself, so one pass sees every literal and knows its namespace.
     *
     * @param array<mixed> $nodes
     * @param list<IdentifierRuleError> $errors
     */
    private function walk(array $nodes, array &$errors): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Namespace_ && $this->isExempt($node->name?->toString() ?? '')) {
                continue;
            }

            $message = $this->hit($node);
            if ($message !== null) {
                $errors[] = RuleErrorBuilder::message($message)
                    ->identifier('connections.typeNamed')
                    ->line($node->getStartLine())
                    ->build();
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->walk([$value], $errors);
                } elseif (\is_array($value)) {
                    $this->walk($value, $errors);
                }
            }
        }
    }

    /** The message for one node that names a connection type, or null. */
    private function hit(Node $node): ?string
    {
        if ($node instanceof String_ && isset($this->types[$node->value])) {
            return \sprintf(
                '"%s" names a connection type outside its adapter. Read the type\'s descriptor from ConnectionTypes, or call the port its module registers. See CODING_STANDARDS.md "One source of truth for Servarr connections".',
                $node->value,
            );
        }

        if ($node instanceof StaticCall && $this->names($node->class, self::SERVARR_TYPE_META)
            && $node->name instanceof Identifier && $node->name->toLowerString() === 'fortype') {
            return 'ServarrTypeMeta::forType() reads one media manager type\'s wire facts outside its adapter. Read the type\'s descriptor from ConnectionTypes, or call the port its module registers.';
        }

        return null;
    }

    private function names(Node $class, string $name): bool
    {
        return $class instanceof Name && $class->toString() === $name;
    }

    private function isExempt(string $namespace): bool
    {
        foreach ($this->exemptNamespaces as $exempt) {
            if ($namespace === $exempt || str_starts_with($namespace, $exempt . '\\')) {
                return true;
            }
        }

        return false;
    }
}
