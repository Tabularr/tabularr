<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\AppDataRoot;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\PathNormalizer;

/**
 * Finds the Mac app this server came from and composes the command that replaces it with a
 * checked release.
 *
 * The Mac app's server runs from a copy beside the app's settings, and `deploy/macos/tabularr-agent.sh`
 * writes the app the copy came from into the copy's `app-location` file, its folder on the first
 * line and its device and inode numbers on the second. An app that was moved or renamed since is
 * found by those numbers. Install Update downloads the release's disk image, checks its SHA-256 against the signed
 * feed, and starts `deploy/macos/update-app.sh` from the copy, which checks the app's signature and
 * notarization, swaps the two app folders, and opens the new app. The Homebrew server is no app,
 * so it updates through `brew upgrade` and never here.
 *
 * docs/DESKTOP.md "macOS" and docs/PACKAGING.md "Updates" describe both halves.
 */
final readonly class MacAppUpdate
{
    public const string SCRIPT = 'deploy/macos/update-app.sh';

    /** The shell that runs the script, which every Mac has. */
    public const string SHELL = '/bin/bash';

    /**
     * @param string|null $programRoot The server's copy, or null for this one.
     * @param bool|null $macApp Whether this server is the Mac app's, or null to ask this host.
     * @param string $volumes The folder macOS answers a device and an inode number in.
     */
    public function __construct(
        private ?string $programRoot = null,
        private ?bool $macApp = null,
        private string $volumes = '/.vol',
    ) {}

    /** Whether this is the Mac app's server, rather than Homebrew's or another system's. */
    public function isMacApp(): bool
    {
        return $this->macApp ?? (HostPlatform::current() === HostPlatform::MacOs && getenv(DesktopServer::MACOS_ENV) === '1');
    }

    /** Whether this is the Mac app's server, with an app to replace and the script to replace it. */
    public function isInstalled(): bool
    {
        return $this->isMacApp() && $this->appFolder() !== null && is_file($this->script());
    }

    /**
     * The app this server's copy came from, or null when the copy names none that exists.
     *
     * An app that is no longer in the folder the copy names is answered as its device and inode
     * numbers under {@see $volumes}, which update-app.sh turns into the app's folder.
     */
    public function appFolder(): ?string
    {
        [$app, $numbers] = $this->recorded();
        if ($app === '') {
            return null;
        }

        return is_dir($app . '/Contents') ? $app : $this->movedApp($numbers);
    }

    /**
     * The version of the app in its place as its Info.plist names it, the first three numbers and
     * the build number such as 0.2.0.26377, or null when it cannot be read.
     *
     * update-app.sh puts the new app in its place while this server still runs, and this server
     * stops only when the new app's server answers, so the app can carry a newer version than the
     * server that asks. build-app.sh and assemble-app.sh write the file as XML.
     */
    public function appVersion(): ?string
    {
        $app = $this->appFolder();
        $plist = $app === null ? false : @file_get_contents($app . '/Contents/Info.plist');
        if (!is_string($plist)) {
            return null;
        }
        $short = self::plistString($plist, 'CFBundleShortVersionString');
        $build = self::plistString($plist, 'CFBundleVersion');

        return $short !== null && $build !== null ? $short . '.' . $build : null;
    }

    /** The folder the app this copy came from lay in when it was recorded, or '' when none was. */
    public function recordedParent(): string
    {
        [$app] = $this->recorded();

        return $app === '' ? '' : dirname($app);
    }

    /** @return array{0: string, 1: string} The app's folder, '' when the copy names none, and its numbers. */
    private function recorded(): array
    {
        $text = @file_get_contents($this->root() . '/app-location');
        [$app, $numbers] = array_map(trim(...), explode("\n", (string) $text, 3)) + ['', ''];

        return PathNormalizer::isAbsolute($app) && str_ends_with($app, '.app') ? [$app, $numbers] : ['', ''];
    }

    /** The app that carries these device and inode numbers, unless it is in the Trash. */
    private function movedApp(string $numbers): ?string
    {
        if (preg_match('/^(\d+) (\d+)$/', $numbers, $number) !== 1) {
            return null;
        }
        $moved = $this->volumes . '/' . $number[1] . '/' . $number[2];
        $inTrash = array_any(
            glob((string) getenv('HOME') . '/.Trash/*.app', GLOB_ONLYDIR) ?: [],
            static fn(string $app): bool => (string) @fileinode($app) === $number[2],
        );

        return is_dir($moved . '/Contents') && !$inTrash ? $moved : null;
    }

    /**
     * The command that replaces the app with the one in the checked disk image, for a POSIX shell.
     *
     * @param string $version The version the signed feed names, which the app in the image must carry.
     * @param string $outcome The file the script writes `checked` or `refused` and its reason to.
     */
    public function command(string $image, string $version, string $outcome): string
    {
        return '/bin/bash ' . CommandLine::quoteFor($this->script(), false)
            . ' --image ' . CommandLine::quoteFor($image, false)
            . ' --app ' . CommandLine::quoteFor((string) $this->appFolder(), false)
            . ' --version ' . CommandLine::quoteFor($version, false)
            . ' --outcome ' . CommandLine::quoteFor($outcome, false);
    }

    /** The numbers of a `<string>` that follows `<key>$key</key>` in an XML property list, or null. */
    private static function plistString(string $plist, string $key): ?string
    {
        return preg_match('~<key>' . preg_quote($key, '~') . '</key>\s*<string>([0-9.]+)</string>~', $plist, $match) === 1 ? $match[1] : null;
    }

    private function script(): string
    {
        return $this->root() . '/' . self::SCRIPT;
    }

    private function root(): string
    {
        return $this->programRoot ?? AppDataRoot::programRoot();
    }
}
