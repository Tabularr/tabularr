<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\ProcessUtils;

/**
 * Picks the {@see PathAnswerProbe} and the {@see PathAnswerPoller} this machine can run.
 *
 * It is static because the boot validator needs a probe before the container exists, and
 * the container binds the same answers. A machine with no child to start asks in process.
 */
final class PathAnswerProbeFactory
{
    private const string SHELL = '/bin/sh';

    private function __construct() {}

    public static function forThisMachine(): PathAnswerProbe
    {
        $child = self::childForThisMachine();

        return $child === null ? new InProcessPathAnswerProbe() : new ChildProcessPathAnswerProbe($child);
    }

    public static function pollerForThisMachine(LoggerInterface $logger): PathAnswerPoller
    {
        $child = self::childForThisMachine();

        return $child === null ? new InProcessPathAnswerPoller() : new ChildProcessPathAnswerPoller($logger, $child);
    }

    /**
     * The poller the stall duty asks about a running task's folders. Linux asks the folder and
     * then its server, {@see PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT}, and every other
     * platform asks what {@see pollerForThisMachine()} asks.
     */
    public static function stallPollerForThisMachine(LoggerInterface $logger): PathAnswerPoller
    {
        $child = self::childForThisMachine(self::stallScriptFor(HostPlatform::current()));

        return $child === null ? new InProcessPathAnswerPoller() : new ChildProcessPathAnswerPoller($logger, $child);
    }

    /** The question the stall duty's POSIX child asks on a platform, or null for its usual one. */
    public static function stallScriptFor(HostPlatform $platform): ?string
    {
        return $platform === HostPlatform::Linux ? PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT : null;
    }

    /**
     * The probe that asks whether the server of a library path answers, which the scan asks of
     * each library path before the walk and after each long wait in it. See
     * {@see PathAnswerChild::POSIX_SERVER_SCRIPT} and, on a Mac,
     * {@see PathAnswerChild::MACOS_SERVER_SCRIPT}.
     * Windows asks as it always does, because its child already tells a silent SMB server by its
     * port.
     */
    public static function serverProbeForThisMachine(): PathAnswerProbe
    {
        $child = self::childForThisMachine(PathAnswerChild::serverScriptFor(HostPlatform::current()));

        return $child === null ? new InProcessPathAnswerProbe() : new ChildProcessPathAnswerProbe($child);
    }

    /**
     * The child for this machine, or null when it has none.
     *
     * @param ?string $posixScript The question a POSIX child asks, or null for the one its
     *        platform asks of every path. Windows always asks its own.
     */
    public static function childForThisMachine(?string $posixScript = null): ?PathAnswerChild
    {
        $windows = HostPlatform::current()->isWindows();

        return self::childFor(
            $windows,
            $windows ? PhpCliCommand::prefix() : [],
            static fn(string $path): bool => $windows ? is_file($path) : is_executable($path),
            $windows ? '' : ProcessUtils::bashPath(),
            $posixScript,
        );
    }

    /**
     * The child for a platform, given the PHP CLI prefix and how to tell that a program exists.
     *
     * Windows needs a real PHP CLI file. `frankenphp php-cli` would cost the Go runtime per
     * question, and a bare `php` off `PATH` may be another installation. A POSIX host asks
     * under bash where it has bash, because only bash closes every inherited descriptor.
     *
     * @param list<string> $php The PHP CLI prefix, as {@see PhpCliCommand::prefix()} gives it.
     * @param \Closure(string): bool $exists Whether a program is there to run.
     * @param string $bash Where bash is, or `''` when this host has none.
     * @param ?string $posixScript The question a POSIX child asks, or null for the one its
     *        platform asks of every path.
     */
    public static function childFor(bool $windows, array $php, \Closure $exists, string $bash = '', ?string $posixScript = null): ?PathAnswerChild
    {
        if ($windows) {
            return count($php) === 1 && $php[0] !== 'php' && $exists($php[0]) ? PathAnswerChild::windows($php) : null;
        }
        if ($bash !== '' && $exists($bash)) {
            return PathAnswerChild::posix($bash, $posixScript);
        }

        return $exists(self::SHELL) ? PathAnswerChild::posix(self::SHELL, $posixScript) : null;
    }
}
