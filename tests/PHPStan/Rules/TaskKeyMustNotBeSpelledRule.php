<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a task key spelled in `src/` or `bin/` anywhere but where the task declares it.
 *
 * The keys are every key `tools/task-keys.json` ever issued, retired ones included, so the
 * rule matches those exactly and no other hexadecimal text. A key counts wherever it stands
 * whole in a string literal, so one inside SQL or a URL is reported too.
 *
 * Three arguments declare a key and are allowed: `key` of `#[Task]`, the key of a
 * `new TaskDefinition`, and `updateTaskKey` or `syncTaskKey` of a `new ConnectionTypeDescriptor`.
 * `TaskRegistry::RETIRED_KEYS` lists the keys no declaration holds any more, so it is allowed too.
 * The migration steps and the current schema are exempt, because they describe stored rows
 * and sit below the task layer. See docs/TASK_ENGINE.md "Task identity" and CODING_STANDARDS.md
 * "Task identity".
 *
 * @implements Rule<FileNode>
 */
final class TaskKeyMustNotBeSpelledRule implements Rule
{
    /** @var list<string> namespaces that describe stored rows, exempt with everything below them */
    public const array EXEMPT_NAMESPACES = ['App\Core\Database\Migration\Steps', 'App\Core\Database\Schema'];

    /** @var list<string> repository folders the rule checks */
    public const array DIRECTORIES = ['src', 'bin'];

    /** @var array<class-string, list<string>> each declaring class, to the parameters that take a key */
    public const array DECLARING_PARAMETERS = [
        Task::class                      => ['key'],
        TaskDefinition::class            => ['key'],
        ConnectionTypeDescriptor::class  => ['updateTaskKey', 'syncTaskKey'],
    ];

    /** The constant of {@see TaskRegistry} that lists the retired keys. */
    public const string RETIRED_CONSTANT = 'RETIRED_KEYS';

    /** Eight lowercase hexadecimal characters that no letter or digit adjoins. */
    private const string KEY_PATTERN = '/(?<![0-9A-Za-z])[0-9a-f]{8}(?![0-9A-Za-z])/';

    /** @var array<string, string> every issued key, to the task name it was issued for */
    private readonly array $keys;

    /** @var array<string, list<int>> each declaring class, to the positions of its key parameters */
    private readonly array $positions;

    private readonly string $root;

    /**
     * @param ReflectionProvider $reflectionProvider Reads where each declaring constructor takes a key.
     * @param string|null $lockPath The task key lock, `tools/task-keys.json` when null.
     * @param string|null $root The repository root, whose `src/` and `bin/` folders the rule checks.
     */
    public function __construct(ReflectionProvider $reflectionProvider, ?string $lockPath = null, ?string $root = null)
    {
        require_once \dirname(__DIR__, 3) . '/tools/task-keys-lock.php';
        $this->keys = \TaskKeysLock::read($lockPath ?? \TaskKeysLock::PATH)->issued;

        $positions = [];
        foreach (self::DECLARING_PARAMETERS as $class => $parameters) {
            $positions[$class] = [];
            $constructor = $reflectionProvider->getClass($class)->getNativeReflection()->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                if (\in_array($parameter->getName(), $parameters, true)) {
                    $positions[$class][] = $parameter->getPosition();
                }
            }
        }
        $this->positions = $positions;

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
        $inScope = false;
        foreach (self::DIRECTORIES as $directory) {
            $inScope = $inScope || SourceTree::pathBelow($file, $directory, $this->root) !== null;
        }
        if (!$inScope) {
            return [];
        }

        $errors = [];
        $declaring = [];
        $this->walk($node->getNodes(), $declaring, $errors);

        return $errors;
    }

    /**
     * Collects the keys spelled in these nodes, skipping an exempt namespace and a declaration.
     *
     * @param array<mixed> $nodes
     * @param array<int, true> $declaring The object ids of the arguments and constants that declare a key.
     * @param list<IdentifierRuleError> $errors
     */
    private function walk(array $nodes, array &$declaring, array &$errors): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof Namespace_ && $this->isExempt($node->name?->toString() ?? '')) {
                continue;
            }
            if ($node instanceof ClassConst && isset($declaring[spl_object_id($node)])) {
                continue;
            }
            if ($node instanceof Arg && isset($declaring[spl_object_id($node)]) && $node->value instanceof String_) {
                continue;
            }
            if ($node instanceof String_ || $node instanceof InterpolatedStringPart) {
                foreach ($this->keysIn($node->value) as $key) {
                    $errors[] = RuleErrorBuilder::message(\sprintf(
                        '"%s" spells the key of the task issued as %s. Name the task by its class through TaskRegistry::keyFor(), or by a role in TaskKeyRoles. See CODING_STANDARDS.md "Task identity".',
                        $key,
                        $this->keys[$key],
                    ))
                        ->identifier('taskKey.spelled')
                        ->line($node->getStartLine())
                        ->build();
                }
                continue;
            }

            foreach ($this->declaringArgs($node) as $arg) {
                $declaring[spl_object_id($arg)] = true;
            }
            if ($node instanceof Class_ && $node->namespacedName?->toString() === TaskRegistry::class) {
                foreach ($node->getConstants() as $constant) {
                    if ($constant->consts[0]->name->toString() === self::RETIRED_CONSTANT) {
                        $declaring[spl_object_id($constant)] = true;
                    }
                }
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->walk([$value], $declaring, $errors);
                } elseif (\is_array($value)) {
                    $this->walk($value, $declaring, $errors);
                }
            }
        }
    }

    /**
     * The arguments of an attribute or a `new` that declare a task key.
     *
     * A named argument declares one when its name is a declaring parameter. A positional one
     * does when it stands at that parameter's position in the constructor.
     *
     * @return list<Arg>
     */
    private function declaringArgs(Node $node): array
    {
        if ($node instanceof Attribute) {
            $class = $node->name->toString();
            $args = $node->args;
        } elseif ($node instanceof New_ && $node->class instanceof Name) {
            $class = $node->class->toString();
            $args = $node->getArgs();
        } else {
            return [];
        }
        $parameters = self::DECLARING_PARAMETERS[$class] ?? null;
        if ($parameters === null) {
            return [];
        }

        $positions = $this->positions[$class] ?? [];

        $declaring = [];
        foreach ($args as $position => $arg) {
            $named = $arg->name?->toString();
            if ($named !== null ? \in_array($named, $parameters, true) : \in_array($position, $positions, true)) {
                $declaring[] = $arg;
            }
        }

        return $declaring;
    }

    /**
     * The issued keys that stand whole in this text.
     *
     * @return list<string>
     */
    private function keysIn(string $text): array
    {
        if (preg_match_all(self::KEY_PATTERN, $text, $matches) === 0) {
            return [];
        }

        return array_values(array_filter($matches[0], fn(string $candidate): bool => isset($this->keys[$candidate])));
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
