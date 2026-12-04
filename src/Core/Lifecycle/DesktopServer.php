<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * Whether this Server runs for the person at the computer: the Windows Desktop shape, or the
 * macOS launch agent the Mac app registers.
 *
 * Those installs listen on loopback unless `server.listen` says otherwise, as
 * {@see \App\Config\Deployment\ListenScope} states. The Windows side is
 * {@see InstallShape::Desktop}, which `deploy/run-app.ps1` exports. The macOS side is
 * {@see self::MACOS_ENV}, which `deploy/macos/com.tabularr.tabularr.server.plist` sets.
 * Homebrew's service block sets nothing, so a Homebrew install serves every interface as
 * the Linux packages do. Anything else, a checkout included, is not a Desktop Server.
 */
final class DesktopServer
{
    /** Set to `1` by the Mac app's launch agent. */
    public const string MACOS_ENV = 'APP_MACOS_DESKTOP';

    private function __construct() {}

    /** Whether the launcher that started this process named a Desktop Server. */
    public static function runsHere(): bool
    {
        return InstallShape::current() === InstallShape::Desktop || getenv(self::MACOS_ENV) === '1';
    }
}
