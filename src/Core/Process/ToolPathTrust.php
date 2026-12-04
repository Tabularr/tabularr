<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Files\AppFileBoundary;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Utils\PathNormalizer;

/**
 * Whether a configured tool path names a program an administrator chose to install.
 *
 * A web request can edit the path, and sign-in can be off for local addresses, so the path itself
 * is no evidence. The web can also write anywhere a library, a work folder or a settings directory
 * names, and those settings change, so a list of places to avoid goes stale the moment a library
 * that received a file is removed. So the rule names what proves a choice, and everything else is
 * refused. Any one of these proves it:
 *
 *  1. The file sits in a folder listed by hand under `tools.trusted_folders` in config.json.
 *  2. The file sits directly in a folder on PATH, or the account cannot change it or any folder on
 *     the way to it.
 *  3. The account can write everywhere, and the file sits in a folder of installed programs, which
 *     {@see AppFileBoundary} refuses to write.
 *
 * Outside a listed folder the file must also carry the tool's name, because an interpreter in
 * `/usr/bin` passes the location test and FFmpeg's arguments would name a file for it to run. This
 * class asks before any spawn, because asking a program for its version already starts it.
 */
final readonly class ToolPathTrust
{
    /** The longest chain of links followed, which is the limit the kernel applies itself. */
    private const int MAX_LINKS = 40;

    /**
     * @param list<string> $trustedFolders
     * @param (\Closure(string): bool)|null $isWritable Whether the account can change a path.
     * @param (\Closure(string): (list<string>|null))|null $stepsTo Every folder and link target on
     *        the way to a path, or null when a link cannot be read.
     */
    public function __construct(
        private array $trustedFolders,
        private bool $accountWritesEverything,
        private ?\Closure $isWritable = null,
        private ?\Closure $stepsTo = null,
    ) {}

    /** The sentence refusing to start $resolved as $tool, or null when it may run. */
    public function refusal(ExternalTool $tool, string $typed, string $resolved): ?string
    {
        if (self::isInsideAny($resolved, $this->trustedFolders) && self::isInsideAny($this->absolute($typed, $resolved), $this->trustedFolders)) {
            return null;
        }

        if (!self::carriesTheToolName($tool, $typed)) {
            return sprintf(
                'Tabularr will not start %s as %s, because that file is not named %s. A person at the server can list its folder under tools.trusted_folders in config.json.',
                $resolved,
                $tool->label(),
                $tool->value,
            );
        }

        if ($this->locationProvesAChoice($typed, $resolved)) {
            return null;
        }

        return sprintf(
            'Tabularr will not start %s as %s, because Tabularr\'s own account could have written that file. Install the tool with an administrator\'s rights, or have a person at the server list its folder under tools.trusted_folders in config.json.',
            $resolved,
            $tool->label(),
        );
    }

    /** Whether a typed path's last name is the tool's, with an optional version and program extension. */
    public static function carriesTheToolName(ExternalTool $tool, string $typed): bool
    {
        $name = basename(PathNormalizer::toUnix($typed));
        $pattern = '/^' . preg_quote($tool->value, '/') . '(?:[-_.]?v?\d[\w.-]*)?(?:\.(?:exe|com|cmd|bat))?$/i';

        return preg_match($pattern, $name) === 1;
    }

    private function locationProvesAChoice(string $typed, string $resolved): bool
    {
        $absolute = $this->absolute($typed, $resolved);
        if (self::isOnPath($resolved) && self::isOnPath($absolute)) {
            return true;
        }

        if ($this->accountWritesEverything) {
            return self::isInsideAny($resolved, ProgramFolders::installFolders()) && self::isInsideAny($absolute, ProgramFolders::installFolders());
        }

        return $this->accountCannotChange($absolute) && $this->accountCannotChange($resolved);
    }

    /**
     * Whether $path sits directly in a folder on PATH, which is all PATH can find. A folder below
     * one proves nothing, because `C:\Windows` is on PATH and the service writes `C:\Windows\Temp`.
     */
    private static function isOnPath(string $path): bool
    {
        $parent = AppFileBoundary::comparisonKey(dirname(PathNormalizer::toUnix($path)));
        foreach (ProgramFolders::pathFolders() as $folder) {
            if (AppFileBoundary::comparisonKey($folder) === $parent) {
                return true;
            }
        }

        return false;
    }

    private function accountCannotChange(string $path): bool
    {
        $steps = $this->stepsTo === null ? self::steps($path) : ($this->stepsTo)($path);
        if ($steps === null) {
            return false;
        }

        foreach ($steps as $step) {
            if ($this->isWritable === null ? self::canChange($step) : ($this->isWritable)($step)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the account can change a folder or a file, when is_writable() says so or a write
     * does. A network folder can answer is_writable() from permissions its server does not apply,
     * so a no is tried: a folder by a probe file, a file by opening it for writing, which writes
     * nothing. Either yes counts, so the check only grows stricter. A folder that takes a new
     * file counts as one the account can change, whatever step of the probe failed after.
     */
    private static function canChange(string $path): bool
    {
        if (is_writable($path)) {
            return true;
        }
        $probe = new DirectoryWriteProbe();

        return is_dir($path) ? $probe->probe($path)->takesNewFiles() : $probe->opensForWriting($path);
    }

    /** The path as typed when it names a location, or the resolved one for a bare name on PATH. */
    private function absolute(string $typed, string $resolved): string
    {
        $unix = PathNormalizer::toUnix($typed);

        return str_starts_with($unix, '/') || preg_match('#^[A-Za-z]:/#', $unix) === 1 ? $typed : $resolved;
    }

    /**
     * The root, every folder on the way to $path and the file, following each link as the kernel
     * does, so a link through a folder the account can write is seen. Null when a link cannot be read.
     *
     * @return list<string>|null
     */
    private static function steps(string $path): ?array
    {
        $pending = explode('/', PathNormalizer::toUnix($path));
        $current = '';
        $visited = ['/'];
        $links = 0;
        while ($pending !== []) {
            $part = (string) array_shift($pending);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                $current = dirname($current === '' ? '/' : $current);
                $current = $current === '/' ? '' : $current;
                continue;
            }

            $next = $current . '/' . $part;
            if (!is_link($next)) {
                $current = $next;
                $visited[] = $current;
                continue;
            }

            $target = readlink($next);
            if ($target === false || ++$links > self::MAX_LINKS) {
                return null;
            }
            if (str_starts_with($target, '/')) {
                $current = '';
            }
            array_unshift($pending, ...explode('/', $target));
        }

        return $visited;
    }

    /** @param list<string> $folders */
    private static function isInsideAny(string $path, array $folders): bool
    {
        $key = AppFileBoundary::comparisonKey($path);
        foreach ($folders as $folder) {
            $folderKey = AppFileBoundary::comparisonKey($folder);
            if ($folderKey !== '' && $folderKey !== '/' && str_starts_with($key, $folderKey . '/')) {
                return true;
            }
        }

        return false;
    }
}
