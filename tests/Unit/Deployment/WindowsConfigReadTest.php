<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Setup's scripts read config.json while the app may be saving it.
 *
 * The app replaces the file by a rename, whose handle has delete access for a moment after the new name
 * is there. Windows refuses every reader that does not share deletion then, which Get-Content does not.
 */
final class WindowsConfigReadTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsPowerShell;

    private const string SOURCE = 'deploy/windows/startup-issue.ps1';

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    public function testAReadIsNotRefusedWhileTheFileIsReplaced(): void
    {
        $root = $this->createTemporaryDirectory('config-read');
        $movies = $root . '\\Movies';
        mkdir($movies);
        file_put_contents($root . '/config.json', json_encode([
            'global_config' => ['trash_dir' => $movies, 'key' => 'abc'],
            'libraries'     => [['id' => 'm', 'name' => "Mus\u{E9}e", 'paths' => [['path' => $movies]]]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame(1, preg_match('/^function Get-KeyFingerprint.*?^}/ms', $this->read('deploy/windows/installer/verify-install.ps1'), $fingerprint));

        $installer = dirname(__DIR__, 3) . '/deploy/windows/installer/';
        $path = self::powerShellString($root);
        $result = $this->powerShell('deploy/windows/grant-library-folders.ps1', implode("\n", [
            "\$root = {$path}",
            '$config = "$root\\config.json"',
            "\$rights = [System.Security.AccessControl.FileSystemRights] 'ReadAttributes, Delete, Synchronize'",
            "\$held = New-Object System.IO.FileStream \$config, 'Open', \$rights, 'ReadWrite, Delete', 4096, 'None'",
            'try {',
            '    $lines = @("refused $(try { $null = Get-Content -LiteralPath $config -ErrorAction Stop; $false } catch { $true })")',
            '    $lines += "grant $((Get-TabularrLocalLibraryFolders $root).Count)"',
            '    . ' . self::powerShellString($installer . 'delete-data-root.ps1'),
            '    $lines += "delete $(@(Get-TabularrFoldersElsewhere $root @("C:\\none")).Count)"',
            '    $read = Get-TabularrLibraryFolders $root',
            '    $lines += "lock $(@($read.Folders).Count) $($read.Unreadable)"',
            '    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . self::powerShellString($installer . 'list-library-paths.ps1') . ' -DataDir $root -Report "$root\\report.txt"',
            '    $lines += "list $LASTEXITCODE"',
            '    $configPath = $config',
            '    ' . ($fingerprint[0] ?? ''),
            '    $lines += "verify $((Get-KeyFingerprint "key").Length)"',
            '    [System.IO.File]::WriteAllText("$root\\said.txt", ($lines -join ", "))',
            '} finally {',
            '    $held.Dispose()',
            '}',
        ]));

        self::assertSame('', $result);
        self::assertSame('refused True, grant 1, delete 1, lock 1 False, list 0, verify 3', file_get_contents($root . '/said.txt'));
        self::assertSame("\xEF\xBB\xBFMus\u{E9}e\t{$movies}\r\n", file_get_contents($root . '/report.txt'));
    }

    /** The copies that run where the shipped file is not are the shipped function, line for line. */
    public function testEveryCopyIsTheSharedFunction(): void
    {
        $pattern = '/^function Read-SharedText\(.*?^}$/ms';
        self::assertSame(1, preg_match($pattern, $this->read(self::SOURCE), $shared));
        self::assertStringContainsString("'ReadWrite, Delete'", $shared[0] ?? '');
        foreach (['list-library-paths', 'lock-data-root', 'verify-install'] as $name) {
            $script = $this->read("deploy/windows/installer/{$name}.ps1");
            self::assertSame(1, preg_match_all($pattern, $script, $copies), $name);
            self::assertSame([$shared[0] ?? ''], $copies[0], $name);
        }
    }

    /** No script of the Windows install reads config.json in a way that refuses the app's save, or is refused by it. */
    public function testNoScriptReadsTheFileUnshared(): void
    {
        $folder = dirname(__DIR__, 3) . '/deploy/windows/';
        $scripts = [...(glob($folder . '*.ps1') ?: []), ...(glob($folder . 'installer/*.ps1') ?: [])];
        self::assertGreaterThan(20, count($scripts));
        foreach ($scripts as $script) {
            self::assertDoesNotMatchRegularExpression(
                '/(?:Get-Content|ReadAll\w+)\b[^\n]*(?:config\.json|\$config(?:Path)?\b)/i',
                (string) file_get_contents($script),
                basename($script),
            );
        }
    }

    private function read(string $relative): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . $relative));
    }
}
