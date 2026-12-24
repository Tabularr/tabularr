<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;

/**
 * Whether the program's files are replaced under the running server now, by a Linux package or by
 * `brew upgrade`.
 *
 * Homebrew starts the server through a link to the version's own folder. `brew upgrade` points the
 * link at the new version's folder and then deletes the old one, while the old server runs until
 * `deploy/run-app.sh` sees that the link has moved. That script hands its processes the link and the
 * folder it named in {@see LINK_ENV} and {@see FOLDER_ENV}, so the old server starts no run once the
 * two differ. It never holds the queue for good, because the same script then stops that server and
 * starts the new one.
 *
 * The Linux packages replace the files while the old server still runs, and a process that starts in
 * those seconds loads half of each version and fails. So the script a package runs before any file
 * changes writes {@see SIGN}, and the script it runs last removes it once the service was
 * restarted: `deploy/debian/preinst` and `postinst`, `%pre` and `%post` of `deploy/rpm/tabularr.spec`,
 * and `pre_upgrade` and `post_upgrade` of `deploy/arch/tabularr.install`. While it stands, the
 * server of the old version starts no run and no script of `bin/`, and the new server starts what
 * waited.
 *
 * That sign cannot hold the queue for good either. It is
 *
 * - empty of meaning to a server that started after it was written, which `deploy/run-app.sh`
 *   tells its processes by handing them the sign it found in {@see SEEN_ENV},
 * - over once the process it names has ended, where the package manager runs as one process,
 * - over {@see SettingsRegistry::PROGRAM_REPLACEMENT_LIMIT_SECONDS} after it was written, and
 * - gone after a restart of the machine, because `/run` is empty then.
 *
 * One state outlasts the process and the time. pacman removes the old files before it writes the new ones, so
 * a pacman that was killed in between leaves a server without a program, which can run nothing until the package
 * is installed again. The sign stands while {@see PROGRAM_FILE} is missing, so a webhook of that time is kept
 * for the server that comes then rather than answered with an error.
 *
 * `/run` belongs to root, so the service account can neither write the sign nor put a link in its
 * place. The sign holds the time it was written, in seconds, and the package manager's process ID,
 * or 0 where that process does not stay until the end.
 */
final readonly class ProgramReplacement
{
    public const string SIGN = '/run/tabularr-replacing';

    /** The sign that stood when this server started, which says nothing about it. */
    public const string SEEN_ENV = 'TABULARR_REPLACEMENT_SEEN';

    /** The link this server was started through, or unset where it was started from its own folder. */
    public const string LINK_ENV = 'TABULARR_PROGRAM_LINK';

    /** The folder that link named when this server started. */
    public const string FOLDER_ENV = 'TABULARR_PROGRAM_FOLDER';

    /** A folder of every version, which holds the script that starts the server. */
    private const string FOLDER_IN_EACH_VERSION = '/deploy';

    /** A file of the program that pacman writes among the last, because it writes them in the order of their names. */
    private const string PROGRAM_FILE = '/web/index.php';

    /** @var \Closure(int): ?bool */
    private \Closure $processIsAlive;

    /**
     * @param string $sign The file, {@see SIGN} outside a test.
     * @param ?\Closure(int): ?bool $processIsAlive {@see ProcessUtils::isAliveWithoutSpawning()} by default.
     * @param ?bool $onLinux Whether this is Linux, which a test names.
     * @param ?string $program The folder of the program, this one outside a test.
     */
    public function __construct(
        private string $sign = self::SIGN,
        ?\Closure $processIsAlive = null,
        private ?bool $onLinux = null,
        private ?string $program = null,
    ) {
        $this->processIsAlive = $processIsAlive ?? ProcessUtils::isAliveWithoutSpawning(...);
    }

    public function isUnderWay(): bool
    {
        return $this->linkHasMoved() || $this->packageSignStands();
    }

    /**
     * Whether the link this server was started through names another folder now, or none.
     *
     * The two are compared by the identity of a folder inside them, read with `lstat()`, because PHP
     * keeps where a link led for two minutes and gives that answer to `realpath()` and `stat()`.
     */
    private function linkHasMoved(): bool
    {
        $link = (string) getenv(self::LINK_ENV);
        $folder = (string) getenv(self::FOLDER_ENV);
        if ($link === '' || $folder === '') {
            return false;
        }
        clearstatcache();
        $now = @lstat($link . self::FOLDER_IN_EACH_VERSION);
        $own = @lstat($folder . self::FOLDER_IN_EACH_VERSION);

        return $now === false || $own === false || $now['ino'] !== $own['ino'] || $now['dev'] !== $own['dev'];
    }

    private function packageSignStands(): bool
    {
        if (!($this->onLinux ?? HostPlatform::current() === HostPlatform::Linux)) {
            return false;
        }
        $sign = @file_get_contents($this->sign, length: 64);
        if ($sign === false || preg_match('/^(\d{1,12}) (\d{1,10})$/', trim($sign), $parts) !== 1) {
            return false;
        }
        if (trim((string) getenv(self::SEEN_ENV)) === trim($sign)) {
            return false;
        }
        clearstatcache();
        if (@lstat(($this->program ?? dirname(__DIR__, 3)) . self::PROGRAM_FILE) === false) {
            return true;
        }
        // A sign from ahead of the clock was written before the clock was set back.
        $age = time() - (int) $parts[1];
        if ($age < 0 || $age > SettingsRegistry::PROGRAM_REPLACEMENT_LIMIT_SECONDS) {
            return false;
        }

        return $parts[2] === '0' || ($this->processIsAlive)((int) $parts[2]) !== false;
    }

    /**
     * The answer of a launcher that starts a script of `bin/`, while the files are replaced, or
     * null when it may start it.
     *
     * @return ?Result<never>
     */
    public function refusal(): ?Result
    {
        return $this->isUnderWay()
            ? Result::dependencyFailure('Tabularr is being updated. Try again in a minute, when the new version has started.', LogLevel::Notice)
            : null;
    }
}
