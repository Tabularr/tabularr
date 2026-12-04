<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags code in `src/` and `bin/` that reads the operating system for itself.
 *
 * It flags `PHP_OS_FAMILY` and `PHP_OS` wherever they are read, and a comparison of
 * `DIRECTORY_SEPARATOR` with a string literal, which is the same question asked through the
 * separator. `DIRECTORY_SEPARATOR` that joins or splits a path is not a comparison and stays.
 * Every site asks `App\Core\Platform\HostPlatform`, so a platform such as macOS is decided in
 * one place. The enum itself is the one reader, and there is no allowlist.
 *
 * @implements Rule<Expr>
 */
final class HostPlatformMustBeAskedRule implements Rule
{
    private const array OS_CONSTANTS = ['PHP_OS_FAMILY', 'PHP_OS'];

    /**
     * @param list<string> $directories Directories the rule applies to, relative to the
     *        repository root.
     * @param string $authority The one class that reads the operating system.
     */
    public function __construct(
        private readonly array $directories = [SourceTree::DIRECTORY, 'bin'],
        private readonly string $authority = 'App\Core\Platform\HostPlatform',
    ) {}

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $constant = $this->osConstant($node) ?? $this->separatorComparison($node);
        if ($constant === null || !$this->inScope($scope)) {
            return [];
        }
        if ($scope->getClassReflection()?->getName() === $this->authority) {
            return [];
        }

        return [$this->error($constant, $node)];
    }

    private function osConstant(Node $node): ?string
    {
        if (!$node instanceof ConstFetch) {
            return null;
        }
        $name = $node->name->toString();

        return \in_array($name, self::OS_CONSTANTS, true) ? $name : null;
    }

    private function separatorComparison(Node $node): ?string
    {
        if (!$node instanceof BinaryOp\Identical
            && !$node instanceof BinaryOp\NotIdentical
            && !$node instanceof BinaryOp\Equal
            && !$node instanceof BinaryOp\NotEqual) {
            return null;
        }
        foreach ([[$node->left, $node->right], [$node->right, $node->left]] as [$constant, $literal]) {
            if ($constant instanceof ConstFetch
                && $constant->name->toString() === 'DIRECTORY_SEPARATOR'
                && $literal instanceof String_) {
                return 'DIRECTORY_SEPARATOR';
            }
        }

        return null;
    }

    private function inScope(Scope $scope): bool
    {
        $file = strtolower(str_replace('\\', '/', $scope->getFile()));
        $root = strtolower(str_replace('\\', '/', \dirname(__DIR__, 3)));
        foreach ($this->directories as $directory) {
            if (str_starts_with($file, $root . '/' . strtolower(trim($directory, '/')) . '/')) {
                return true;
            }
        }

        return false;
    }

    private function error(string $constant, Node $node): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            'Ask HostPlatform::current() which operating system this is instead of reading %s. '
            . 'HostPlatform is the one place a platform such as macOS is decided. '
            . 'See CODING_STANDARDS.md "The host platform".',
            $constant === 'DIRECTORY_SEPARATOR' ? 'it from DIRECTORY_SEPARATOR' : $constant,
        ))
            ->identifier('platform.readDirectly')
            ->line($node->getStartLine())
            ->build();
    }
}
