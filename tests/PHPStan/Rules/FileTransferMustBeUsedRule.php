<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags the global `rename()` and `copy()` anywhere in `App\` outside a named allowlist of
 * non-media callers.
 *
 *  Both functions lie about what they did. Across filesystems `rename()` returns
 * `EXDEV`, and PHP hides it: on Linux it falls back to its own copy through the plain-files
 * wrapper, on Windows it passes `MOVEFILE_COPY_ALLOWED` to `MoveFileEx`. So a line that
 * reads as an atomic directory-entry swap can be a 30 GB copy that nothing verified,
 * nothing retried, and that leaves a partial file under a real name when it dies. `copy()`
 * has the same shape without the disguise. That is not a hypothetical: the shape
 * "rename, else copy, compare size, unlink" was hand-rolled four times in this app with
 * small differences, `TrashFileMover` and the in-place rename had no fallback at all, and
 * every verification anywhere was a size comparison.
 *
 * {@see \App\Core\Files\FileTransfer} is the one owner of media-file bytes: same-device
 * detection before anything is attempted, a streamed copy into the destination's own temp
 * directory, `fsync`, sampled-window verification, an atomic rename into place, retries
 * with a backoff, and the source dropped last. Every task, processor and library helper
 * goes through it.
 *
 * What the allowlist is for
 *
 * Not "this call is fine". "this call is not a media file". The exempt callers write
 * their own small files (a config document, a log archive, a downloaded tool, a database
 * staging copy) where the atomicity of a same-directory `rename()` is precisely the
 * property they want and a media-aware engine would be the wrong tool: `SqliteFileSwap`
 * in particular depends on `rename()` NEVER becoming a copy, because a copy would write
 * into the inode every open SQLite connection still holds. Each entry names a reason in
 * `phpstan.neon`; an entry without one is a hole, not a decision.
 *
 * `FileMutationMustUseInstallerRule` guards the layer above this one. That a library
 * file's identity transition is recorded. The two are not alternatives: one is about
 * bookkeeping, this one is about bytes.
 *
 * @implements Rule<FuncCall>
 */
final class FileTransferMustBeUsedRule implements Rule
{
    /** @var list<string> */
    private const array GUARDED_FUNCTIONS = ['rename', 'copy'];

    /**
     * @param string   $namespacePrefix    Only code inside this namespace is enforced.
     * @param string[] $allowlistedClasses Fully-qualified classes that do not move media files.
     */
    public function __construct(
        private readonly string $namespacePrefix = 'App\\',
        private readonly array  $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name) {
            return []; // A dynamic call. Nothing to resolve statically.
        }

        // The unqualified name is what matters: `\rename()`, `rename()` and a `use function`
        // alias all reach the same global function, and a method called rename() is a
        // MethodCall node and never arrives here at all.
        $function = strtolower($node->name->getLast());
        if (!in_array($function, self::GUARDED_FUNCTIONS, true)) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection === null) {
            return []; // File-scope code in web/ or bin/. An entry point, not a task.
        }

        $className = $classReflection->getName();
        if (!str_starts_with($className, $this->namespacePrefix)) {
            return [];
        }

        if (in_array($className, $this->allowlistedClasses, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                '%s() moves bytes without the ladder: across filesystems PHP performs its own '
                . 'unverified copy and reports only true or false, so a failure can leave a partial '
                . 'file under a real name. Move media files through App\Core\Files\FileTransfer '
                . '(move/copy/rename), which detects the device first, verifies what it wrote and '
                . 'retries what is worth retrying. A caller that does not move media files is '
                . 'allowlisted in phpstan.neon with its reason.',
                $function,
            ))
                ->identifier('fileTransfer.mustBeUsed')
                ->line($node->getStartLine())
                ->build(),
        ];
    }
}
