<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ProcessUtils;

/**
 * Whether a Linux package replaces the program's files under the running server now.
 *
 * The packages replace the files while the old server still runs, and a process that starts in
 * those seconds loads half of each version and fails. So the script a package runs before any file
 * changes writes {@see SIGN}, and the script it runs last removes it once the service was
 * restarted: `deploy/debian/preinst` and `postinst`, `%pre` and `%post` of `deploy/rpm/tabularr.spec`,
 * and `pre_upgrade` and `post_upgrade` of `deploy/arch/tabularr.install`. While it stands, the
 * server of the old version starts no run and no script of `bin/`, and the new server starts what
 * waited.
 *
 * Nothing can hold the queue for good. The sign is
 *
 * - empty of meaning to a server that started after it was written, which `deploy/run-app.sh`
 *   tells its processes by handing them the sign it found in {@see SEEN_ENV},
 * - over once the process it names has ended, where the package manager runs as one process,
 * - over {@see SettingsRegistry::PROGRAM_REPLACEMENT_LIMIT_SECONDS} after it was written, and
 * - gone after a restart of the machine, because `/run` is empty then.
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

    /** @var \Closure(int): ?bool */
    private \Closure $processIsAlive;

    /**
     * @param string $sign The file, {@see SIGN} outside a test.
     * @param ?\Closure(int): ?bool $processIsAlive {@see ProcessUtils::isAliveWithoutSpawning()} by default.
     * @param ?bool $onLinux Whether this is Linux, which a test names.
     */
    public function __construct(
        private string $sign = self::SIGN,
        ?\Closure $processIsAlive = null,
        private ?bool $onLinux = null,
    ) {
        $this->processIsAlive = $processIsAlive ?? ProcessUtils::isAliveWithoutSpawning(...);
    }

    public function isUnderWay(): bool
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
