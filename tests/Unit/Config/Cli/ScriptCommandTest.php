<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\ScriptCommand;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/** The help of `bin/run.php` names the command an installed copy has, on each platform. */
final class ScriptCommandTest extends TestCase
{
    public function testALinuxPackageRunsTheBundledRuntimeAsTheAppsAccount(): void
    {
        self::assertSame(
            ['sudo -u tabularr env TABULARR_DATA_DIR=/var/lib/tabularr PHPRC=/opt/tabularr/deploy/php.posix.ini /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/bin/run.php'],
            ScriptCommand::on(HostPlatform::Linux, 'run', '/opt/tabularr', '/var/lib/tabularr', true, false, false),
        );
    }

    public function testAMacInstallRunsAsThePersonSignedIn(): void
    {
        self::assertSame(
            ["env TABULARR_DATA_DIR='/Users/kim/Library/Application Support/Tabularr' PHPRC=/Applications/Tabularr.app/server/deploy/php.posix.ini /Applications/Tabularr.app/server/runtime/frankenphp/frankenphp php-cli /Applications/Tabularr.app/server/bin/run.php"],
            ScriptCommand::on(HostPlatform::MacOs, 'run', '/Applications/Tabularr.app/server', '/Users/kim/Library/Application Support/Tabularr', true, false, false),
        );
    }

    public function testWindowsSetsTheDataRootAndTheIniBeforeTheRuntime(): void
    {
        self::assertSame(
            [
                "\$env:TABULARR_DATA_DIR = 'C:\\ProgramData\\Tabularr'",
                "\$env:PHPRC = 'C:\\ProgramData\\Tabularr\\runtime\\php'",
                "& 'C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe' php-cli 'C:\\Program Files\\Tabularr\\bin\\run.php'",
            ],
            ScriptCommand::on(HostPlatform::Windows, 'run', 'C:/Program Files/Tabularr', 'C:/ProgramData/Tabularr', true, false, false),
        );
    }

    public function testAQuoteInAPathStaysOneArgument(): void
    {
        self::assertSame(
            ["sudo -u tabularr env TABULARR_DATA_DIR='/srv/kim'\\''s data' PHPRC=/opt/tabularr/deploy/php.posix.ini /opt/tabularr/runtime/frankenphp/frankenphp php-cli /opt/tabularr/bin/run.php"],
            ScriptCommand::on(HostPlatform::Linux, 'run', '/opt/tabularr', "/srv/kim's data", true, false, false),
        );
        self::assertSame("\$env:TABULARR_DATA_DIR = 'D:\\Kim''s Data'", ScriptCommand::on(HostPlatform::Windows, 'run', 'C:/T', "D:/Kim's Data", true, false, false)[0]);
    }

    public function testAContainerRunsTheScriptThroughItsRuntime(): void
    {
        self::assertSame(['docker exec --user tabularr tabularr frankenphp php-cli /app/bin/run.php'], ScriptCommand::on(HostPlatform::Linux, 'run', '/app', '/data', true, true, false));
        self::assertSame(['podman exec --user tabularr tabularr frankenphp php-cli /app/bin/run.php'], ScriptCommand::on(HostPlatform::Linux, 'run', '/app', '/data', true, true, true));
    }

    public function testACheckoutRunsItsOwnPhp(): void
    {
        self::assertSame(['php bin/run.php'], ScriptCommand::on(HostPlatform::Linux, 'run', '/home/kim/tabularr', '/home/kim/tabularr/data', false, false, false));
    }
}
