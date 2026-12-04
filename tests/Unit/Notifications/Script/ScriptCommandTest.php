<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Script;

use App\Core\Platform\HostPlatform;
use App\Notifications\Script\ScriptCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * The argv list each platform runs a script with, and the files each one refuses: an
 * extension Windows does not run, a batch file whose path holds `%`, and a POSIX file without
 * a `#!` line or the executable bit.
 */
final class ScriptCommandTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function windowsCommands(): iterable
    {
        yield 'an exe' => ['notify.exe', ['C:/data/scripts/notify.exe']];
        yield 'a cmd' => ['notify.cmd', ['C:/data/scripts/notify.cmd']];
        yield 'a bat in capitals' => ['NOTIFY.BAT', ['C:/data/scripts/NOTIFY.BAT']];
        yield 'a PowerShell script' => ['notify.ps1', ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', 'C:/data/scripts/notify.ps1']];
        yield 'a PowerShell script with a percent sign' => ['100%.ps1', ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', 'C:/data/scripts/100%.ps1']];
    }

    /** @param list<string> $argv */
    #[DataProvider('windowsCommands')]
    public function testWindowsRunsEachFileItCanRun(string $name, array $argv): void
    {
        $command = ScriptCommand::forFile($name, 'C:/data/scripts/' . $name, HostPlatform::Windows);

        self::assertTrue($command->isSuccess(), $command->getMessage());
        self::assertSame($argv, $command->getValue()->argv());
    }

    /** @return iterable<string, array{string, string}> */
    public static function windowsRefusals(): iterable
    {
        yield 'a shell script' => ['notify.sh', 'notify.sh cannot run on Windows, which runs .exe, .cmd, .bat, and .ps1 files.'];
        yield 'a Python script' => ['notify.py', 'notify.py cannot run on Windows'];
        yield 'no extension' => ['notify', 'notify cannot run on Windows'];
        yield 'a cmd with a percent sign' => ['100%.cmd', '100%.cmd cannot run, because cmd.exe reads the % in its path as a variable.'];
    }

    #[DataProvider('windowsRefusals')]
    public function testWindowsRefusesWhatItCannotRunSafely(string $name, string $reason): void
    {
        $command = ScriptCommand::forFile($name, 'C:/data/scripts/' . $name, HostPlatform::Windows);

        self::assertTrue($command->isInvalidArgumentFailure());
        self::assertStringContainsString($reason, $command->getMessage());
    }

    public function testABatchFileInAFolderWithAPercentSignIsRefused(): void
    {
        $command = ScriptCommand::forFile('notify.cmd', 'C:/100%/scripts/notify.cmd', HostPlatform::Windows);

        self::assertTrue($command->isInvalidArgumentFailure());
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function posixRefusals(): iterable
    {
        yield 'a text file with no #! line' => ["echo hello\n", 0755, 'cannot run. A script needs the executable bit, set with chmod +x, and a first line naming its interpreter, such as #!/bin/sh.'];
        yield 'a script without the executable bit' => ["#!/bin/sh\necho hello\n", 0644, 'cannot run. A script needs the executable bit, set with chmod +x, and a first line naming its interpreter, such as #!/bin/sh.'];
    }

    /** POSIX refuses both before posix_spawn() would, which answers "Exec format error" and "Permission denied". */
    #[DataProvider('posixRefusals')]
    public function testPosixRefusesAFileItCannotSpawn(string $body, int $mode, string $reason): void
    {
        $path = sys_get_temp_dir() . '/script-command-' . bin2hex(random_bytes(4)) . '.sh';
        file_put_contents($path, $body);
        chmod($path, $mode);
        try {
            $refused = ScriptCommand::forFile('notify.sh', $path, HostPlatform::Linux);
            self::assertTrue($refused->isInvalidArgumentFailure());
            self::assertSame('notify.sh ' . $reason, $refused->getMessage());
        } finally {
            unlink($path);
        }
    }

    /** The executable bit is a POSIX mode, which a Windows host cannot set on a script. */
    #[RequiresOperatingSystemFamily('Linux')]
    public function testPosixRunsAnExecutableScriptItself(): void
    {
        $path = sys_get_temp_dir() . '/script-command-' . bin2hex(random_bytes(4)) . '.sh';
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0755);
        try {
            $command = ScriptCommand::forFile('notify.sh', $path, HostPlatform::Linux);
            self::assertTrue($command->isSuccess(), $command->getMessage());
            self::assertSame([$path], $command->getValue()->argv());
        } finally {
            unlink($path);
        }
    }
}
