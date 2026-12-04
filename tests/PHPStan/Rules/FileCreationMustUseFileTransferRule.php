<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a global call that creates a file or folder anywhere in `App\` outside a named
 * allowlist of callers that never write into a library.
 *
 * Outside the data root, what the app creates takes the permissions its folder implies, and
 * {@see \App\Core\Files\FileTransfer} is the only code that applies that rule. A file made with
 * `file_put_contents()`, `fopen()` in a writing mode, `touch()`, `tempnam()`, `link()` or
 * `symlink()`, and a folder made with `mkdir()`, land at the service's umask instead. On a
 * `.deb` or `.rpm` that is `0640` and `0750`, which the other members of a library's group
 * cannot change. `FileTransfer::writeFile()` and `FileTransfer::createDirectory()` are the
 * replacements.
 *
 * An `fopen()` or `new SplFileObject()` whose literal mode starts with `r`, with `b`, `t`, `+`
 * or the close-on-exec `e` or the non-blocking `n` after it, or whose target is a `php://`
 * stream, creates no file and is not flagged. A mode that is not a literal is
 * flagged, because nothing here can tell what it opens. An external tool told to write into
 * a library is out of reach of this rule.
 *
 * The allowlist means "this caller only writes under the data root, into an output temp
 * folder that FileTransfer places from, or in place over a file that keeps its own mode".
 * Each entry in `phpstan.neon` names which, and an entry without a reason is a hole.
 *
 * @implements Rule<Node\Expr>
 */
final class FileCreationMustUseFileTransferRule implements Rule
{
    /** @var list<string> */
    private const array CREATING_FUNCTIONS = ['file_put_contents', 'touch', 'mkdir', 'tempnam', 'link', 'symlink'];

    /** @var list<string> The functions whose mode argument decides whether they create. */
    private const array OPENING_FUNCTIONS = ['fopen'];

    /**
     * @param string   $namespacePrefix    Only code inside this namespace is enforced.
     * @param string[] $allowlistedClasses Fully-qualified classes that never write into a library.
     */
    public function __construct(
        private readonly string $namespacePrefix = 'App\\',
        private readonly array  $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $function = $this->creatingCall($node);
        if ($function === null) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return []; // File-scope code in web/ or bin/. An entry point, not a writer.
        }

        $className = $classReflection->getName();
        if (!str_starts_with($className, $this->namespacePrefix)
            || in_array($className, $this->allowlistedClasses, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                '%s creates a file or folder at the service umask. Outside the data root that is '
                . 'a 0640 file or a 0750 folder, which the other members of a library\'s group '
                . 'cannot change. Create it through App\Core\Files\FileTransfer (writeFile, '
                . 'createDirectory, move or copy), which gives it the permissions its folder '
                . 'implies. A caller that never writes into a library is allowlisted in '
                . 'phpstan.neon with its reason.',
                $function,
            ))
                ->identifier('fileCreation.mustUseFileTransfer')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /** The call's display name when `$node` creates a file or folder, and null otherwise. */
    private function creatingCall(Node $node): ?string
    {
        if ($node instanceof FuncCall && $node->name instanceof Name) {
            // The unqualified name, because `\mkdir()`, `mkdir()` and a `use function` alias
            // all reach the same global function.
            $function = strtolower($node->name->getLast());
            if (in_array($function, self::CREATING_FUNCTIONS, true)) {
                return $function . '()';
            }
            if (in_array($function, self::OPENING_FUNCTIONS, true) && $this->opensToCreate($node->getArgs())) {
                return $function . '()';
            }

            return null;
        }

        if ($node instanceof New_ && $node->class instanceof Name
            && strtolower($node->class->getLast()) === 'splfileobject'
            && $this->opensToCreate($node->getArgs(), 'r')) {
            return 'new SplFileObject()';
        }

        return null;
    }

    /**
     * Whether an open can create a file. A `php://` stream is not a file, and a literal mode
     * that starts with `r` only opens a file that exists, which keeps its mode. Anything else,
     * a mode that is not a literal included, may create one.
     *
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     */
    private function opensToCreate(array $args, ?string $defaultMode = null): bool
    {
        $target = $args[0] ?? null;
        if ($target instanceof Node\Arg && str_starts_with($this->leadingLiteral($target->value), 'php://')) {
            return false;
        }

        $mode = $args[1] ?? null;
        if (!$mode instanceof Node\Arg) {
            return $defaultMode === null;
        }
        if (!$mode->value instanceof String_) {
            return true;
        }

        return preg_match('/^r[bten+]*$/', $mode->value->value) !== 1;
    }

    /** The literal text an expression starts with, such as `php://temp` in `'php://temp/' . $size`. */
    private function leadingLiteral(Node\Expr $expression): string
    {
        while ($expression instanceof Node\Expr\BinaryOp\Concat) {
            $expression = $expression->left;
        }

        return $expression instanceof String_ ? $expression->value : '';
    }
}
