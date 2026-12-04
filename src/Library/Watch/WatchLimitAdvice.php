<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Files\FolderAccessAdvice;

/**
 * How to raise the kernel's inotify watch limit: the value to raise it to and the commands that
 * set it now and keep it after a restart.
 *
 * The watch-limit row on Settings, Status and the monitoring guide name the same commands, so
 * both come from here. In a container the limit belongs to the host's kernel, which the
 * container cannot change, so the commands run on the host.
 */
final class WatchLimitAdvice
{
    /** The file the persisting command writes, read by `systemd-sysctl` at every boot. */
    public const string SYSCTL_FILE = '/etc/sysctl.d/60-tabularr-inotify.conf';

    /** The value is rounded up to a multiple of this, so a suggestion survives some growth. */
    private const int ROUNDING = 65536;

    /** The headroom a suggestion adds to what the libraries need now. */
    private const float HEADROOM = 1.25;

    /**
     * The limit to suggest for libraries that need `$needed` watches: a quarter more than they
     * need, rounded up to a multiple of 65,536, and always above `$current`.
     */
    public static function suggestedLimit(int $needed, int $current): int
    {
        $wanted = (int) ceil(max(1, $needed) * self::HEADROOM / self::ROUNDING) * self::ROUNDING;

        return max($wanted, (intdiv(max(0, $current), self::ROUNDING) + 1) * self::ROUNDING);
    }

    /**
     * The commands that raise the limit to `$value` now and keep it after a restart.
     *
     * @return list<string>
     */
    public static function commands(int $value): array
    {
        return [
            'sudo sysctl fs.inotify.max_user_watches=' . $value,
            'echo fs.inotify.max_user_watches=' . $value . ' | sudo tee ' . self::SYSCTL_FILE,
        ];
    }

    /** Whether this process runs in a Docker or Podman container, where the commands run on the host. */
    public static function inContainer(): bool
    {
        foreach (FolderAccessAdvice::CONTAINER_MARKERS as $marker) {
            if (@file_exists($marker)) {
                return true;
            }
        }

        return false;
    }
}
