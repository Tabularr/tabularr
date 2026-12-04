<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Config\Model\MediaKind;
use App\Core\Utils\PathNormalizer;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags code in `src/` that decides something by comparing a media kind's spelling.
 *
 * A spelling is any string `MediaKind` produces: a case's backing value, or what one of its
 * public instance methods without parameters returns for a case. A spelling a new method adds
 * is covered without editing this rule. Four forms decide something and are reported:
 *
 * - a spelling on one side of `===`, `!==`, `==` or `!=`,
 * - a spelling as a `match` arm condition,
 * - a spelling in the literal haystack of `in_array()`,
 * - a quoted spelling in an SQL string after `kind =`, `kind IN (`, `library_type =`,
 *   `library_type IN (` or `media_type =`.
 *
 * `MediaKind` and `MediaKindGrain` are exempt, and so are the adapters, being the namespaces
 * under `App\Connections` other than `App\Connections\Registry`, the migration steps and the
 * current schema, which describe the stored values. {@see NOT_A_KIND} names the methods where
 * a spelling is another word that happens to match. No file is allowed to decide by a spelling.
 * See docs/MEDIA_KINDS.md.
 *
 * @implements Rule<FileNode>
 */
final class MediaKindMustNotBeSpelledRule implements Rule
{
    /** @var list<string> classes exempt wherever they are */
    public const array EXEMPT_CLASSES = ['App\Config\Model\MediaKind', 'App\Config\Model\MediaKindGrain'];

    /** @var list<string> namespaces exempt besides the adapters */
    public const array EXEMPT_NAMESPACES = ['App\Core\Database\Migration\Steps', 'App\Core\Database\Schema'];

    /** The namespace that holds one folder per adapter. */
    public const string CONNECTIONS_NAMESPACE = 'App\Connections';

    /** The one folder under `App\Connections` that is not an adapter. */
    public const string REGISTRY_NAMESPACE = 'App\Connections\Registry';

    /**
     * Methods where a spelling is a different word, keyed `Class::method`.
     *
     * A hit inside the method is skipped only for the spellings its entry lists. The rule's
     * test fails on an entry that no longer skips a hit.
     *
     * @var array<string, array{spellings: list<string>, reason: string}>
     */
    public const array NOT_A_KIND = [
        'App\Library\Rename\FilenameTemplateEngine::skipReason' => [
            'spellings' => ['episode'],
            'reason' => 'The spelling names the episode token of a filename template, which the token table owns.',
        ],
        'App\MediaTable\Fields\MediaColumnReferenceCatalog::defaultDisplayWidth' => [
            'spellings' => ['album'],
            'reason' => 'The spelling names the album column of the media table.',
        ],
        'App\Web\Query\MediaTableWhereBuilder::buildWhere' => [
            'spellings' => ['movie', 'episode'],
            'reason' => 'The spellings are the media table row type, which MEDIA_KINDS.md keeps apart from the kind.',
        ],
    ];

    /** A kind column compared with `=` or listed in `IN (`, and the text up to the next `)`. */
    private const string SQL_PATTERN = '/\b(?:kind\s*(?:=|IN\s*\()|library_type\s*(?:=|IN\s*\()|media_type\s*=)([^)]*)/i';

    /** @var array<string, true> */
    private readonly array $spellings;

    /** @var array<string, array<string, true>> `Class::method` => spelling => true */
    private readonly array $notAKind;

    /** @var array<string, true> */
    private readonly array $exemptClasses;

    private readonly string $root;

    /**
     * @param ReflectionProvider $reflectionProvider Reads the enum's methods.
     * @param array<string, array{spellings: list<string>, reason: string}> $notAKind
     * @param class-string<\BackedEnum> $kinds The enum whose cases and methods give the spellings.
     * @param list<string> $exemptClasses Classes that may spell a kind, being its authority.
     * @param string|null $root The repository root, whose `src/` folder the rule checks.
     */
    public function __construct(
        ReflectionProvider $reflectionProvider,
        array $notAKind = self::NOT_A_KIND,
        string $kinds = MediaKind::class,
        array $exemptClasses = self::EXEMPT_CLASSES,
        ?string $root = null,
    ) {
        $this->exemptClasses = array_fill_keys($exemptClasses, true);
        $this->spellings = array_fill_keys(self::spellingsOf($reflectionProvider, $kinds), true);

        $skipped = [];
        foreach ($notAKind as $method => $entry) {
            $skipped[$method] = array_fill_keys($entry['spellings'], true);
        }
        $this->notAKind = $skipped;

        $root ??= \dirname(__DIR__, 3);
        $this->root = PathNormalizer::normalize(realpath($root) ?: $root);
    }

    /**
     * Every string the enum produces for a case: its value and each string method's answer.
     *
     * @param class-string<\BackedEnum> $kinds
     * @return list<string>
     */
    public static function spellingsOf(ReflectionProvider $reflectionProvider, string $kinds): array
    {
        $methods = [];
        foreach ($reflectionProvider->getClass($kinds)->getNativeReflection()->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            if (!$method->isStatic() && $method->getNumberOfParameters() === 0
                && $type instanceof \ReflectionNamedType && $type->getName() === 'string') {
                $methods[] = $method->getName();
            }
        }

        $spellings = [];
        foreach ($kinds::cases() as $kind) {
            $spellings[] = (string) $kind->value;
            foreach ($methods as $method) {
                $spelling = $kind->{$method}();
                if (\is_string($spelling)) {
                    $spellings[] = $spelling;
                }
            }
        }

        return array_values(array_unique($spellings));
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FileNode);

        $file = PathNormalizer::normalize($scope->getFile());
        if (SourceTree::relativePath($file, $this->root) === null) {
            return [];
        }

        $errors = [];
        $this->walk($node->getNodes(), '', '', $errors);

        return $errors;
    }

    /**
     * Collects the hits in these nodes, skipping an exempt namespace or class.
     *
     * The rule walks the file itself, so one pass sees every literal and knows the namespace,
     * class and method it stands in.
     *
     * @param array<mixed> $nodes
     * @param string $class The class the nodes stand in, or an empty string.
     * @param string $method `Class::method` for the method the nodes stand in, or an empty string.
     * @param list<IdentifierRuleError> $errors
     */
    private function walk(array $nodes, string $class, string $method, array &$errors): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            $nodeClass = $class;
            $nodeMethod = $method;
            if ($node instanceof Namespace_) {
                if ($this->isExempt($node->name?->toString() ?? '')) {
                    continue;
                }
            } elseif ($node instanceof ClassLike && $node->namespacedName !== null) {
                $nodeClass = $node->namespacedName->toString();
                if (isset($this->exemptClasses[$nodeClass])) {
                    continue;
                }
            } elseif ($node instanceof ClassMethod) {
                $nodeMethod = $class . '::' . $node->name->toString();
            }

            foreach ($this->hits($node) as $spelling) {
                if (isset($this->notAKind[$nodeMethod][$spelling])) {
                    continue;
                }
                $errors[] = RuleErrorBuilder::message(\sprintf(
                    '"%s" spells a media kind where it decides something. Compare a MediaKind case, or ask MediaKind for the rule. See docs/MEDIA_KINDS.md.',
                    $spelling,
                ))
                    ->identifier('mediaKind.spelled')
                    ->line($node->getStartLine())
                    ->build();
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->walk([$value], $nodeClass, $nodeMethod, $errors);
                } elseif (\is_array($value)) {
                    $this->walk($value, $nodeClass, $nodeMethod, $errors);
                }
            }
        }
    }

    /**
     * The spellings one node decides on.
     *
     * @return list<string>
     */
    private function hits(Node $node): array
    {
        if ($node instanceof BinaryOp\Identical || $node instanceof BinaryOp\NotIdentical
            || $node instanceof BinaryOp\Equal || $node instanceof BinaryOp\NotEqual) {
            return $this->spelled([$node->left, $node->right]);
        }

        if ($node instanceof MatchArm) {
            return $this->spelled($node->conds ?? []);
        }

        if ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'in_array') {
            $haystack = $node->getArgs()[1]->value ?? null;
            if (!$haystack instanceof Array_) {
                return [];
            }
            $items = [];
            foreach ($haystack->items as $item) {
                $items[] = $item->value;
            }

            return $this->spelled($items);
        }

        if ($node instanceof String_ || $node instanceof InterpolatedStringPart) {
            return $this->sqlSpellings($node->value);
        }

        return [];
    }

    /**
     * The spellings among these expressions that are string literals.
     *
     * @param array<Node> $expressions
     * @return list<string>
     */
    private function spelled(array $expressions): array
    {
        $hits = [];
        foreach ($expressions as $expression) {
            if ($expression instanceof String_ && isset($this->spellings[$expression->value])) {
                $hits[] = $expression->value;
            }
        }

        return $hits;
    }

    /**
     * The quoted spellings a kind column is compared with or listed against in this SQL.
     *
     * Only the quoted values that start the text after the operator count, so `kind = :kind`
     * and a value later in the statement are not read.
     *
     * @return list<string>
     */
    private function sqlSpellings(string $sql): array
    {
        if (preg_match_all(self::SQL_PATTERN, $sql, $matches) === 0) {
            return [];
        }

        $hits = [];
        foreach ($matches[1] as $tail) {
            preg_match_all("/\\G\\s*'([^']*)'\\s*,?/", $tail, $quoted);
            foreach ($quoted[1] as $value) {
                if (isset($this->spellings[$value])) {
                    $hits[] = $value;
                }
            }
        }

        return $hits;
    }

    private function isExempt(string $namespace): bool
    {
        foreach (self::EXEMPT_NAMESPACES as $exempt) {
            if ($namespace === $exempt || str_starts_with($namespace, $exempt . '\\')) {
                return true;
            }
        }

        return str_starts_with($namespace, self::CONNECTIONS_NAMESPACE . '\\')
            && $namespace !== self::REGISTRY_NAMESPACE
            && !str_starts_with($namespace, self::REGISTRY_NAMESPACE . '\\');
    }
}
