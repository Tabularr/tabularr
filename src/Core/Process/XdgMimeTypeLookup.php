<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Asks `xdg-mime query filetype` for a file's type, then `mimetype`, then `file` outside a desktop
 * session.
 *
 * `xdg-mime` is the lookup `xdg-open` uses. Both come from xdg-utils and pick the same backend
 * for the session they run in: `kmimetypefinder` on KDE, `gio` on GNOME and Xfce, and
 * `mimetype` or `file` elsewhere. Both inherit the server's environment, so they see the same
 * session. An Xfce desktop without the `gio` command answers nothing while `exo-open` still
 * types the file through the GIO library, so `mimetype`, which reads the same rules, follows.
 * `file` reads rules of its own, so its answer counts only where no session runs and `xdg-open`
 * types by `file` too. Each gives up after ten seconds, because a path on a dead mount can hold it.
 */
final class XdgMimeTypeLookup implements DesktopTypeLookup
{
    private const int TIMEOUT_SECONDS = 10;

    /**
     * The desktops xdg-utils hands to their own type reader, matched case-insensitively against
     * the start of each `:`-separated name in `XDG_CURRENT_DESKTOP` and `DESKTOP_SESSION`.
     */
    public const array DESKTOP_NAMES = [
        'cinnamon', 'x-cinnamon', 'deepin', 'enlightenment', 'gnome', 'kde', 'lubuntu', 'lxde', 'lxqt',
        'mate', 'xfce',
    ];

    /** The variables whose presence means a desktop session, a display among them. */
    public const array SESSION_VARIABLES = [
        'KDE_FULL_SESSION', 'GNOME_DESKTOP_SESSION_ID', 'MATE_DESKTOP_SESSION_ID', 'LXQT_SESSION_CONFIG',
        'DISPLAY', 'WAYLAND_DISPLAY',
    ];

    /** The environment is this process's own unless a test passes one. */
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ?bool $inDesktopSession = null,
    ) {}

    public function typeOf(string $path): ?string
    {
        foreach (self::commandsFor($path, $this->inDesktopSession ?? self::isDesktopSession(getenv())) as $command) {
            $type = $this->answer($command);
            if ($type !== null) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The lookups asked in order, where the first to name a type wins.
     *
     * @return list<CommandLine>
     */
    public static function commandsFor(string $path, bool $inDesktopSession): array
    {
        $commands = [
            CommandLine::create('xdg-mime')->with('query')->with('filetype')->with($path),
            CommandLine::create('mimetype')->with('--brief')->with('--dereference')->with($path),
        ];
        if (!$inDesktopSession) {
            $commands[] = CommandLine::create('file')->with('--brief')->with('--dereference')->with('--mime-type')->with($path);
        }

        return $commands;
    }

    /**
     * Whether the environment names a desktop or a display.
     *
     * A desktop xdg-utils does not name, such as sway, still counts. There `xdg-mime` already
     * answers through `mimetype` or `file`, so leaving `file` out changes nothing.
     *
     * @param array<string, string> $environment
     */
    public static function isDesktopSession(array $environment): bool
    {
        foreach (self::SESSION_VARIABLES as $variable) {
            if (($environment[$variable] ?? '') !== '') {
                return true;
            }
        }

        $names = explode(':', strtolower(($environment['XDG_CURRENT_DESKTOP'] ?? '') . ':' . ($environment['DESKTOP_SESSION'] ?? '')));
        foreach ($names as $name) {
            foreach (self::DESKTOP_NAMES as $desktop) {
                if (str_starts_with(trim($name), $desktop)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The type named on the first line of an answer, without parameters such as `charset`, or
     * null when that line is not a type name.
     */
    public static function typeIn(string $answer): ?string
    {
        $line = strtok($answer, "\r\n");
        $type = strtolower(trim(explode(';', $line === false ? '' : $line)[0]));

        return preg_match('~^[a-z0-9][a-z0-9.+_-]*/[a-z0-9][a-z0-9.+_-]*$~', $type) === 1 ? $type : null;
    }

    private function answer(CommandLine $command): ?string
    {
        $ran = $this->runner->runWithTimeout($command, self::TIMEOUT_SECONDS);
        $answered = !$ran->isFailure() && $this->runner->returnCode() === 0;
        $stdout = $this->runner->stdout();
        $this->runner->clearOutput();

        return $answered ? self::typeIn($stdout) : null;
    }
}
