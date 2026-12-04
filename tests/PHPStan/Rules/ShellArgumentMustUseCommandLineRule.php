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
 * Flags `escapeshellarg()` / `escapeshellcmd()` outside the few classes that may build a
 * shell command string.
 *
 * On Windows `escapeshellarg()` does not quote `%`, `!` and `"`. It replaces them with
 * a space, because the string it produces is bound for `cmd.exe` where no quoting can
 * suppress `%`-expansion. Both characters are legal in filenames and common in this
 * library (`Airplane!.srt`, `Movie 100%.mkv`), so every command built by concatenating
 * `escapeshellarg($file)` addressed a path that does not exist, on Windows only. The
 * failure was silent in the worst way: the child reported "file not found", the batch
 * loop logged it and moved on, and the run reported success with a few files skipped.
 *
 * The fix was to stop building strings: commands are {@see \App\Core\Process\CommandLine}
 * argv lists handed to `proc_open()`, which bypasses `cmd.exe` entirely. This rule is what
 * keeps them that way. The pull toward `'-i ' . escapeshellarg($path)` is strong, it
 * reads as *more* careful than passing the raw value, and on the development host's own POSIX
 * habits it looks right. Nothing below the process boundary can see the difference, so
 * without a gate here the next command builder reintroduces the bug and nobody notices
 * until a user with a `%` in a filename reports that a task "does nothing".
 *
 * The allowlist is the set of places that genuinely cannot use argv, each of which
 * documents why in its own docblock:
 *
 *   - `CommandLine` itself. POSIX rendering delegates to `escapeshellarg()`, where it is
 *     correct and where production runs.
 *   - `ProcessUtils`. Builds a POSIX `sh -c` / `bash -c` script, which is a shell by
 *     construction.
 *   - `ToolPathResolver`. Supplies the quoted program token for the above.
 *   - the three launchers and the HLS supervisor. Their POSIX branch backgrounds through
 *     a real shell (`… & echo $!`), which is the only way to learn the child's pid.
 *
 * Note what the allowlist is NOT: permission to put a media path on a shell command
 * line. Every entry above either runs POSIX-only or keeps user-controlled paths off the
 * command line. Adding a class here is
 * a decision about which shell parses the string, not a waiver.
 *
 * @implements Rule<FuncCall>
 */
final class ShellArgumentMustUseCommandLineRule implements Rule
{
    private const array BANNED_FUNCTIONS = ['escapeshellarg', 'escapeshellcmd'];

    /**
     * @param string[] $allowlistedClasses FQCNs that may build a shell command string.
     * @param string[] $allowlistedPrefixes FQCN prefixes to skip entirely. `Tests\` is there
     *   because the suite has to be able to call the hazard. Something must pin that
     *   `escapeshellarg()` still deletes `%` on Windows, and `ToolPathResolverTest` has to
     *   assert `command()`'s quoting contract in the terms it is written in. Test code is not
     *   deployed, so nothing here reaches a shell in production.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedPrefixes = [],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name) {
            return [];
        }

        $function = \strtolower($node->name->toString());
        if (!\in_array($function, self::BANNED_FUNCTIONS, true)) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                $function . '() must not be used to build a command. On Windows it replaces '
                . '"%", "!" and \'"\' with SPACES, so a media file named "Airplane!.srt" or '
                . '"Movie 100%.mkv" gets a path that does not exist — and the failure is silent. '
                . 'Build an App\\Core\\Process\\CommandLine and pass its argv() to proc_open(), '
                . 'which bypasses cmd.exe. If this call site genuinely cannot use argv, say why '
                . 'in its docblock and add the class to the rule\'s allowlist in phpstan.neon.',
            )
                ->identifier('command.escapeshellargBanned')
                ->build(),
        ];
    }

    private function isAllowlisted(string $className): bool
    {
        if (\in_array($className, $this->allowlistedClasses, true)) {
            return true;
        }
        foreach ($this->allowlistedPrefixes as $prefix) {
            if (\str_starts_with($className, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
