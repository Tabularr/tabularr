<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a read of a file's extension by hand, `pathinfo($path, PATHINFO_EXTENSION)` or a
 * `pathinfo($path)` whose array holds it, anywhere in `App\` and in the views under `src/`,
 * outside a named allowlist.
 *
 * Tabularr names a file that waits for its place, a staged output among them, with
 * `.tabularr-part` after its own extension, and a trash copy with `.trashed`. A reader that takes
 * the last extension of such a name reads `tabularr-part` or `trashed`, so Edit Cues told a person
 * that a staged SRT file was no subtitle. `App\Core\Files\FileExtension::of()` reads the extension
 * before either ending, so every reader of what a file is reads it there.
 *
 * What the allowlist is for
 *
 * A reader that must see the ending itself: the library scan's filter and walk, a folder listing
 * that finds a library's files, and what decides which files a media server reads, where the ending
 * is what keeps a waiting or trashed file unread, and a writer that takes a name apart to build
 * another, which keeps whatever ending the name has. A schema step and the artwork cache read paths
 * that can be neither. An entry is a class, a `Class::method`, or a namespace that ends in a
 * backslash, and each names its reason in `phpstan.neon`.
 *
 * @implements Rule<FuncCall>
 */
final class FileExtensionMustBeReadThroughItsOwnerRule implements Rule
{
    private const int PATHINFO_EXTENSION = 4;

    /**
     * @param string       $namespacePrefix Only code inside this namespace, and the views under src/, is enforced.
     * @param list<string> $allowlist       Classes, `Class::method` entries, and namespaces ending in a backslash.
     */
    public function __construct(
        private readonly string $namespacePrefix = 'App\\',
        private readonly array  $allowlist = [],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);
        if (!$node->name instanceof Name || strtolower($node->name->getLast()) !== 'pathinfo' || !$this->readsTheExtension($node)) {
            return [];
        }
        $class = $scope->getClassReflection()?->getName();
        if ($class === null) {
            // File-scope code is a view only under src/, which is enforced; an entry point is not.
            if (!str_contains(str_replace('\\', '/', $scope->getFile()), '/src/')) {
                return [];
            }
        } elseif (!str_starts_with($class, $this->namespacePrefix) || $this->isAllowed($class, $scope->getFunctionName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'pathinfo() reads the last extension of a name, which is tabularr-part for a file that waits '
                . 'for its place, a staged output among them, and trashed for a trash copy. Read what a file '
                . 'is with App\Core\Files\FileExtension::of(), which reads the extension before either ending. '
                . 'A reader that must see the ending itself, or that reads a path that can be neither, is '
                . 'allowlisted in phpstan.neon with its reason.',
            )
                ->identifier('fileExtension.readByHand')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /** True when the call returns the extension: with PATHINFO_EXTENSION, or with no flag, in its array. */
    private function readsTheExtension(FuncCall $node): bool
    {
        $flag = $node->getArgs()[1]->value ?? null;

        return $flag === null
            || ($flag instanceof ConstFetch && $flag->name->toString() === 'PATHINFO_EXTENSION')
            || ($flag instanceof Int_ && ($flag->value & self::PATHINFO_EXTENSION) !== 0);
    }

    private function isAllowed(string $class, ?string $method): bool
    {
        foreach ($this->allowlist as $entry) {
            if ($entry === $class
                || ($method !== null && $entry === $class . '::' . $method)
                || (str_ends_with($entry, '\\') && str_starts_with($class, $entry))) {
                return true;
            }
        }

        return false;
    }
}
