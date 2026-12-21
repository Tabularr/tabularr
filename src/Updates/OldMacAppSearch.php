<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Files\FolderListing;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\ProcessUtils;

/**
 * Looks for the earlier version of the Mac app that an update left beside the new one.
 *
 * `deploy/macos/update-app.sh` swaps the new app with the old one and then deletes the old one,
 * which lies in a hidden folder by then, `.Tabularr.app.update-<process number>`, or
 * `.Tabularr.app.old-<process number>` on a volume that cannot swap two folders. macOS lets an
 * account rename an app in a folder it may write to and not delete what another account put into
 * that app, so an app that another account installed stays. Only the disk is asked, so the answer is
 * true for as long as the folder is there and ends with it.
 *
 * A folder of this account's own is never answered, because the server's next start deletes it
 * (`finish_stopped_update` in `deploy/run-app.sh`), and neither is one whose update still runs or
 * one that holds no earlier version, which is the copy of an update that never took the app's place.
 */
final readonly class OldMacAppSearch
{
    /** @var \Closure(string): bool */
    private \Closure $isOwn;

    /** @var \Closure(int): string */
    private \Closure $commandOf;

    /**
     * @param ?\Closure(string): bool $isOwn Whether this account owns a folder, read from the disk by default.
     * @param ?\Closure(int): string $commandOf A process's command line by its number, `ps`'s by default and '' for none.
     * @param ?string $runningBuild The build number of this server, {@see AppVersion::build()} by default.
     */
    public function __construct(
        private MacAppUpdate $app = new MacAppUpdate(),
        ?\Closure $isOwn = null,
        ?\Closure $commandOf = null,
        private ?string $runningBuild = null,
    ) {
        $this->isOwn = $isOwn ?? self::ownsIt(...);
        $this->commandOf = $commandOf ?? self::command(...);
    }

    /** The earlier version that is left, or null when there is none, as on every system but macOS. */
    public function find(): ?OldMacApp
    {
        if (!$this->app->isMacApp()) {
            return null;
        }
        // The app may have moved since the update, and what the update left stays where it was, which
        // is one of the two folders macOS keeps apps in unless the person chose another.
        $folders = array_unique(array_filter([
            $this->app->recordedParent(),
            '/Applications',
            getenv('HOME') . '/Applications',
        ]));
        foreach ($folders as $folder) {
            foreach (@FolderListing::scan($folder) ?: [] as $name) {
                if (preg_match('/^\.Tabularr\.app\.(?:update|old)-(\d+)$/', $name, $process) !== 1) {
                    continue;
                }
                $version = $this->earlierVersionIn($folder . '/' . $name);
                if ($version !== null && !($this->isOwn)($folder . '/' . $name) && !$this->isInUse((int) $process[1])) {
                    return new OldMacApp($folder, $name, $version);
                }
            }
        }

        return null;
    }

    /**
     * The version of the app in a folder when it is an earlier one than this server's, or null. Build
     * numbers decide, because two builds can share a version.
     */
    private function earlierVersionIn(string $folder): ?string
    {
        $info = (string) @file_get_contents($folder . '/Contents/Info.plist');
        $value = static fn(string $key): string => preg_match('~<key>' . $key . '</key>\s*<string>([^<]*)</string>~', $info, $found) === 1 ? $found[1] : '';
        $version = $value('CFBundleShortVersionString');
        $build = $value('CFBundleVersion');

        return $version !== '' && ctype_digit($build) && (int) $build < (int) ($this->runningBuild ?? AppVersion::build()) ? $version : null;
    }

    /**
     * Whether the update that made the folder still runs. macOS names another account's process by
     * its program alone, in parentheses, so any shell under that number counts.
     */
    private function isInUse(int $process): bool
    {
        $command = ($this->commandOf)($process);

        return str_contains($command, 'update-app.sh') || in_array(basename(trim($command, '()-')), ['bash', 'sh'], true);
    }

    private static function ownsIt(string $folder): bool
    {
        return function_exists('posix_geteuid') && @fileowner($folder) === posix_geteuid();
    }

    private static function command(int $process): string
    {
        if (HostPlatform::current()->isWindows() || !ProcessUtils::isAlive($process)) {
            return '';
        }
        $said = (new CommandOutputReader())->read(CommandLine::create('ps')->with('-p', (string) $process, '-o', 'command='), [1], 2.0);

        return $said->isSuccess() ? trim($said->getValue()) : '';
    }
}
