<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\RecoveryCodeCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tools/Provisioning/RecoveryCodeCommand.php
 *
 * The command under the Recovery Code field reads the code when a person pastes it into
 * PowerShell as it is shown, whatever the data folder's path holds. PowerShell reads the
 * typographic single quotes ‘ and ’ as quote marks too, so a folder such as "Pat’s media"
 * ended the quoted path early and the command failed.
 */
final class RecoveryCodeCommandRunsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string}> */
    public static function folderNames(): iterable
    {
        yield 'a space' => ['my media'];
        yield 'a single quote' => ["o'brien"];
        yield 'a typographic apostrophe' => ['Pat’s media'];
        yield 'a typographic opening quote' => ['the ‘best’ shows'];
        yield 'a low quote' => ['a‚b‛c'];
        yield 'letters past ASCII' => ['Ünïcødé 映画'];
        yield 'a dollar sign and a backtick' => ['cost $HOME `x`'];
    }

    #[DataProvider('folderNames')]
    public function testThePowerShellQuotingDoublesEveryKindOfSingleQuote(string $folder): void
    {
        $command = RecoveryCodeCommand::forHost(new HostPackageManager(HostDistribution::Windows, 'host', AppInstall::Package), 'C:/Data/' . $folder . '/runtime/database-recovery-code', 'host')->command;

        $quoted = substr($command, strlen("Get-Content -LiteralPath '"), -1);
        self::assertSame('C:\\Data\\' . $folder . '\\runtime\\database-recovery-code', preg_replace("/(['‘’‚‛])\\1/u", '$1', $quoted), 'Each quote mark of the path is doubled.');
        self::assertDoesNotMatchRegularExpression("/(?<!['‘’‚‛])['‘’‚‛](?!['‘’‚‛])/u", $quoted, 'No quote mark stands alone inside the quotes.');
    }

    #[DataProvider('folderNames')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function testPowerShellReadsTheCodeAtThatPath(string $folder): void
    {
        $file = $this->createTemporaryDirectory('recovery-code') . '/' . $folder . '/runtime/database-recovery-code';
        self::assertTrue(mkdir(dirname($file), 0777, true));
        self::assertNotFalse(file_put_contents($file, 'CODE-1234'));
        $command = RecoveryCodeCommand::forHost(new HostPackageManager(HostDistribution::Windows, 'host', AppInstall::Package), $file, 'host')->command;
        // The command goes to PowerShell as a script file read as UTF-8, as text pasted into a
        // window reaches it, so no argument quoting of this test stands between them.
        $script = dirname($file, 3) . '/read.ps1';
        self::assertNotFalse(file_put_contents($script, "\u{FEFF}" . $command . "\n"));

        $process = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame('CODE-1234', trim($out), $command . "\n" . $err);
    }
}
