<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PHPStan\Analyser\Scope;

/**
 * Decides whether an analyzed node sits in an application entry point: a standalone
 * script under `bin/` or `web/` that boots the app rather than living inside it.
 *
 * `web/` and `bin/` joined phpstan.neon's `paths` after a closure in web/index.php
 * referenced an uncaptured `$kernel`, resolved it to null, and took the FrankenPHP
 * worker tier down. A `variable.undefined` that no analysis was looking for.
 * Analyzing those twelve files turned up six errors, but three came from rules written
 * for application code that do not describe an entry point: return a Result instead of
 * throwing, log before sending an error payload, and do not swallow a caught exception.
 * An entry point has no Result chain to return into, no injected logger, and often no
 * container yet. It reports to STDERR or BootError and exits. Those three rules exempt
 * it.
 *
 * The test is the file path, not "has no enclosing class".
 * {@see NoBootstrapUsageOutsideEntrypointRule} documents file-scope as the entry-point
 * test, and that is wrong here. `src/Web/Views/*.php` are PHP templates: dozens of
 * files, all file scope, all application code. Keying on file scope would exempt every
 * view from all three rules. A grep for file-scope statements under src/ returns the
 * view templates.
 *
 * The directories are configured in phpstan.neon rather than hard-coded here, so the
 * exemption is visible where the rules are wired up. Each one matches from the repository
 * root through {@see SourceTree}. A substring test such as `/bin/` would also match a
 * checkout that sits inside a folder of that name, and exempt every file from all three
 * rules.
 */
final class EntryPointScope
{
    private function __construct() {}

    /**
     * True when the file being analyzed lies in one of the configured entry-point
     * directories.
     *
     * @param list<string>|string[] $directories Directories relative to the repository
     *        root, such as 'web' or 'bin'. Surrounding slashes and Windows separators are
     *        ignored, so '/web/' names the same directory.
     */
    public static function matches(Scope $scope, array $directories): bool
    {
        return self::containsFile($scope->getFile(), $directories);
    }

    /**
     * True when `$file` lies in one of `$directories`.
     *
     * @param list<string>|string[] $directories As for {@see matches()}.
     * @param string|null $root A normalized repository root, the real one when null.
     */
    public static function containsFile(string $file, array $directories, ?string $root = null): bool
    {
        foreach ($directories as $directory) {
            if (SourceTree::pathBelow($file, $directory, $root) !== null) {
                return true;
            }
        }

        return false;
    }
}
