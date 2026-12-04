<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<FuncCall> Keeps `is_writable()` from deciding whether the app may write.
 *
 * PHP answers it from what the platform believes, no for a folder on a Windows share that takes
 * writes. `DirectoryWriteProbe` answers by a write. The allowlist names the callers that only
 * try again by a write after a no, so their check grows stricter and never looser.
 */
final class IsWritableMustNotDecideRule implements Rule
{
    /** @var array<string, string> Source-relative paths with the reason each call remains. */
    private const array ALLOWLIST = [
        'Core/Database/SqliteConnectionFactory.php' => 'A no is tried by a write on Windows. On POSIX a write check would drop this process\'s SQLite locks.',
        'Core/Process/ToolPathTrust.php' => 'A yes refuses a tool, and a no is tried by a write, so either answer can only refuse.',
    ];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly ?string $repositoryRoot = null,
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        assert($node instanceof FuncCall);
        if (!$node->name instanceof Name || !$this->reflectionProvider->hasFunction($node->name, $scope)) {
            return [];
        }
        $name = strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName());
        if ($name !== 'is_writable' && $name !== 'is_writeable') {
            return [];
        }
        $path = SourceTree::relativePath($scope->getFile(), $this->repositoryRoot);
        if ($path === null || isset(self::ALLOWLIST[$path])) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Ask App\Core\Files\DirectoryWriteProbe whether the app may write here. '
            . 'is_writable() answers no for a folder on a Windows share that takes writes.',
        )->identifier('files.isWritable')->build()];
    }
}
