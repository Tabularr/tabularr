<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\ScriptTaskApi;
use App\Core\Utils\PathNormalizer;
use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Holds every file under a listed folder to the names a script task may use.
 *
 * A name resolves to a PHP built-in, to a class marked `#[ScriptTaskApi]`, or to a class in the
 * file's own folder. A folder joins {@see FOLDERS} when every file in it passes, so the list is
 * the proof that built-in and outside code share one contract. `ScriptTaskFileShape` makes the
 * same check on a user's machine, where PHPStan never runs. Constants are not read.
 *
 * @implements Rule<FileNode>
 */
final class ScriptTaskApiOnlyRule implements Rule
{
    /** @var list<string> repository folders whose files hold to the public set */
    public const array FOLDERS = ['examples/script-tasks', 'src/Tasks/User/Find'];

    /** @var list<string> */
    private readonly array $folders;

    private readonly string $root;

    /**
     * @param list<string>|null $folders The folders to check, {@see FOLDERS} when null.
     * @param string|null $root The repository root the folders are relative to.
     */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        ?array $folders = null,
        ?string $root = null,
    ) {
        $this->folders = $folders ?? self::FOLDERS;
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
        if (!$this->isChecked($file)) {
            return [];
        }

        $errors = [];
        $this->collect($node->getNodes(), '', \dirname($file), $errors);

        return $errors;
    }

    private function isChecked(string $file): bool
    {
        foreach ($this->folders as $folder) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($this->root . '/' . trim($folder, '/'), $file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks each class and function name under $nodes.
     *
     * @param array<mixed> $nodes
     * @param list<IdentifierRuleError> $errors
     */
    private function collect(array $nodes, string $namespace, string $folder, array &$errors): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            if ($node instanceof Namespace_) {
                $namespace = $node->name?->toString() ?? '';
            } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
                $this->checkFunction($node->name, $namespace, $errors);
                $this->collect($node->args, $namespace, $folder, $errors);
                continue;
            } elseif ($node instanceof ConstFetch) {
                continue;
            } elseif ($node instanceof FullyQualified) {
                $this->checkClass($node, $folder, $errors);
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $value = $node->{$subNodeName};
                if ($value instanceof Node) {
                    $this->collect([$value], $namespace, $folder, $errors);
                } elseif (\is_array($value)) {
                    $this->collect($value, $namespace, $folder, $errors);
                }
            }
        }
    }

    /** @param list<IdentifierRuleError> $errors */
    private function checkClass(FullyQualified $name, string $folder, array &$errors): void
    {
        $className = $name->toString();
        if (!$this->reflectionProvider->hasClass($className)) {
            return;
        }
        $class = $this->reflectionProvider->getClass($className);
        if ($class->isBuiltin() || $class->getNativeReflection()->getAttributes(ScriptTaskApi::class) !== []) {
            return;
        }
        $declaredIn = $class->getFileName();
        if ($declaredIn !== null && PathNormalizer::equalsOnDisk(\dirname(PathNormalizer::normalize($declaredIn)), $folder)) {
            return;
        }

        $errors[] = RuleErrorBuilder::message(\sprintf(
            '%s is not in the public set of script tasks. A script names PHP built-ins, classes marked #[ScriptTaskApi] and classes in its own folder.',
            $class->getName(),
        ))->identifier('scriptTask.outsideApi')->line($name->getStartLine())->build();
    }

    /** @param list<IdentifierRuleError> $errors */
    private function checkFunction(Name $name, string $namespace, array &$errors): void
    {
        $candidates = $name instanceof FullyQualified || $namespace === ''
            ? [$name->toString()]
            : [$namespace . '\\' . $name->toString(), $name->toString()];
        foreach ($candidates as $candidate) {
            if (!$this->reflectionProvider->hasFunction(new Name($candidate), null)) {
                continue;
            }
            if ($this->reflectionProvider->getFunction(new Name($candidate), null)->isBuiltin()) {
                return;
            }
            $errors[] = RuleErrorBuilder::message(\sprintf(
                'The function %s is not a PHP built-in, and a script task calls built-in functions only.',
                $candidate,
            ))->identifier('scriptTask.outsideApi')->line($name->getStartLine())->build();
            return;
        }
    }
}
