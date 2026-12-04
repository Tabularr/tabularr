<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Data roots, the folders their links lead to, and runs of
 * `deploy/windows/installer/lock-data-root.ps1` on them, elevated under Windows PowerShell,
 * all in one process.
 */
trait LocksDataRoots
{
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;
    use RunsPowerShell;

    private const string SCRIPT = 'deploy/windows/installer/lock-data-root.ps1';

    private const string USERS = 'S-1-5-32-545';

    private const string SERVICE = 'S-1-5-80-903710829-906727006-437359954-487035435-4215636635';

    /** Whether this process is elevated, asked once. */
    private static ?bool $elevated = null;

    /** @var list<string> junctions to unlink before the temporary directory goes */
    private array $junctions = [];

    protected function tearDown(): void
    {
        // The temporary directory's removal unlinks entries, which a junction refuses. One that
        // leads nowhere is no directory to PHP and goes the same way.
        foreach ($this->junctions as $junction) {
            @rmdir($junction);
        }
        $this->removeDirectoryLinks();
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** @return array{int, string} the exit code and the report */
    private function check(string $root): array
    {
        return $this->runScript(['-DataDir', $root]);
    }

    /** @return array{int, string} the exit code and the report */
    private function close(string $root, string $account = ''): array
    {
        return $this->runScript(['-DataDir', $root, '-Close', ...($account === '' ? [] : ['-Account', $account])]);
    }

    /** @return array{int, string} the exit code and the report */
    private function prepare(string $root, string $account = ''): array
    {
        return $this->runScript(['-DataDir', $root, '-Prepare', ...($account === '' ? [] : ['-Account', $account])]);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function runScript(array $arguments): array
    {
        $report = $this->createTemporaryDirectory('data-root-report') . '\\report.txt';
        [$code, $errors] = $this->runPowerShellScript(self::SCRIPT, [...$arguments, '-Report', $report]);
        $text = is_file($report) ? (string) file_get_contents($report) : '';

        return [$code, $text . $errors];
    }

    /**
     * A folder outside the data root that a link will name. It is owned by SYSTEM, grants
     * Everyone read to what inherits, and holds a file that inherits nothing, so a walk
     * that reaches it changes its owner or opens the file.
     */
    private function protectedFolder(): string
    {
        $folder = $this->folder('elsewhere');
        mkdir($folder . '\\inner');
        file_put_contents($folder . '\\inner\\secret.txt', "secret\n");
        $this->setEntries($folder, 'D:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FR;;;WD)');
        $this->setEntries($folder . '\\inner\\secret.txt', 'D:P(A;;FA;;;SY)(A;;FA;;;BA)');
        $this->ps("& icacls.exe '{$folder}' /setowner '*S-1-5-18' /T /C /Q | Out-Null; 'ok'");

        return $folder;
    }

    /**
     * A data root that is the Administrators group's junction to a folder on another "drive",
     * a folder whose Users entry everything below it inherits, as a second NTFS volume gives
     * Authenticated Users Modify. The folder holds config.json and a database. With `$below` it
     * sits in a folder of that name, which inherits the same entry. With `$closed` the folder itself
     * carries the entries of a close that was stopped before it reached what the folder holds.
     *
     * @return array{string, string} the data root and the folder it leads to
     */
    private function linkedDataRoot(string $name, string $below = '', bool $closed = true): array
    {
        $drive = $this->folder($name . '-drive');
        $this->letUsersChange($drive, 'InheritOnly');
        $landing = $drive . ($below === '' ? '' : '\\' . $below) . '\\TabularrData';
        mkdir($landing . '\\databases', 0777, true);
        file_put_contents($landing . '\\config.json', "{}\n");
        file_put_contents($landing . '\\databases\\tabularr.db', "db\n");
        $this->giveToAdministrators($landing);
        if ($closed) {
            $this->markClosed($landing);
        }
        $root = $this->folder($name . '-programdata') . '\\Tabularr';
        $this->junction($root, $landing);
        $this->giveToAdministrators($root);

        return [$root, $landing];
    }

    /**
     * A data root Administrators own whose `databases` is their junction to a folder of its own
     * on another "drive", as linkedDataRoot() makes one. With `$below` that folder sits in a
     * folder of that name.
     *
     * @return array{string, string, string} the data root, the link in it, and the folder it leads to
     */
    private function dataRootWithAnInnerLink(string $name, string $below = ''): array
    {
        $root = $this->folder($name . '-programdata') . '\\Tabularr';
        mkdir($root);
        file_put_contents($root . '\\config.json', "{}\n");
        $this->giveToAdministrators($root);
        $landing = $this->openFolderOnADrive($name, $below);
        $this->administratorsJunction($root . '\\databases', $landing);

        return [$root, $root . '\\databases', $landing];
    }

    /** A folder holding a database and a subfolder, on a "drive" whose Users entry everything below it inherits. */
    private function openFolderOnADrive(string $name, string $below = ''): string
    {
        $drive = $this->folder($name . '-drive');
        $this->letUsersChange($drive, 'InheritOnly');
        $folder = $drive . ($below === '' ? '' : '\\' . $below) . '\\TabularrFolder';
        mkdir($folder . '\\below', 0777, true);
        file_put_contents($folder . '\\tabularr.db', "db\n");
        $this->giveToAdministrators($folder);

        return $folder;
    }

    private function administratorsJunction(string $path, string $target): void
    {
        $this->junction($path, $target);
        $this->giveToAdministrators($path);
    }

    /**
     * Makes the Administrators group own a folder, or a link itself, as icacls /setowner with /L
     * does. This and the two below start no process.
     */
    private function giveToAdministrators(string $path): void
    {
        $this->ps("\$acl = New-Object System.Security.AccessControl.DirectorySecurity; \$acl.SetOwner((New-Object System.Security.Principal.SecurityIdentifier 'S-1-5-32-544')); [System.IO.Directory]::SetAccessControl('{$path}', \$acl); 'ok'");
    }

    /**
     * Adds the entry icacls writes for `Users:(OI)(CI)M`, or for `Users:(OI)(CI)(IO)M`.
     *
     * @param 'None'|'InheritOnly' $propagation
     */
    private function letUsersChange(string $folder, string $propagation): void
    {
        $this->ps("\$acl = Get-Acl -LiteralPath '{$folder}'; \$acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule (New-Object System.Security.Principal.SecurityIdentifier '" . self::USERS . "'), 'Modify', 'ContainerInherit, ObjectInherit', '{$propagation}', 'Allow')); [System.IO.Directory]::SetAccessControl('{$folder}', \$acl); 'ok'");
    }

    /** Replaces the entries of a folder or a file with the ones in the SDDL. */
    private function setEntries(string $path, string $sddl): void
    {
        $this->ps("\$acl = Get-Acl -LiteralPath '{$path}'; \$acl.SetSecurityDescriptorSddlForm('{$sddl}', 'Access'); (Get-Item -LiteralPath '{$path}' -Force).SetAccessControl(\$acl); 'ok'");
    }

    /** A data root every local user may change, with config.json and two cached files in it. */
    private function openDataRoot(string $name): string
    {
        $root = $this->folder($name);
        mkdir($root . '\\cache');
        file_put_contents($root . '\\config.json', "{}\n");
        file_put_contents($root . '\\cache\\own.jpg', "own\n");
        file_put_contents($root . '\\cache\\stale.jpg', "stale\n");
        $this->letUsersChange($root, 'None');

        return $root;
    }

    /**
     * The cached file, its entries written behind Windows' propagation, without the one it
     * inherits for S-1-3-4. Anything that writes the root's entries through icacls or .NET gives
     * that entry back.
     */
    private function staleFile(string $root, string $file = ''): string
    {
        $file = $file === '' ? $root . '\\cache\\stale.jpg' : $file;
        $this->writeEntries($file, 'D:AI(A;ID;FA;;;SY)(A;ID;FA;;;BA)');

        return $file;
    }

    /** Gives a folder the entries of a close that was stopped before it reached what the folder holds. */
    private function markClosed(string $folder): void
    {
        $this->writeEntries($folder, 'D:PAI(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;RC;;;OW)');
    }

    /** Writes a path's own entries, in SDDL, and nothing below it. */
    private function writeEntries(string $path, string $sddl): void
    {
        $this->ps("if (-not ('TabularrFolderEntries' -as [type])) { Add-Type -TypeDefinition \$TabularrFolderEntriesSource }; \$sd = New-Object System.Security.AccessControl.RawSecurityDescriptor '{$sddl}'; \$bytes = New-Object byte[] \$sd.BinaryLength; \$sd.GetBinaryForm(\$bytes, 0); [TabularrFolderEntries]::Set('{$path}', \$bytes); 'ok'");
    }

    private function grantService(string $root): string
    {
        $grants = dirname(__DIR__, 3) . '/deploy/windows/grant-library-folders.ps1';

        return $this->ps(". '{$grants}'; Add-TabularrFolderRule '{$root}' '" . self::SERVICE . "' 'FullControl' \$true");
    }

    /** Owner and entries of the folder a link names and of everything in it. */
    private function targetState(string $folder): string
    {
        return $this->ps("(@(Get-Item -LiteralPath '{$folder}' -Force) + @(Get-ChildItem -LiteralPath '{$folder}' -Recurse -Force) | ForEach-Object { \$_.FullName + ' ' + (Get-Acl -LiteralPath \$_.FullName).Sddl }) -join '|'");
    }

    private function junction(string $path, string $target): void
    {
        $this->junctions[] = $path;
        $this->ps("New-Item -ItemType Junction -Path '{$path}' -Target '{$target}' | Out-Null; 'ok'");
    }

    private function owner(string $path): string
    {
        return $this->ps("(Get-Acl -LiteralPath '{$path}').GetOwner([System.Security.Principal.SecurityIdentifier]).Value");
    }

    private function sddl(string $path): string
    {
        return $this->ps("(Get-Acl -LiteralPath '{$path}').Sddl");
    }

    /** 'True' when the folder's entries are protected, so it inherits none from its parent. */
    private function protectedAcl(string $path): string
    {
        return $this->ps("(Get-Acl -LiteralPath '{$path}').AreAccessRulesProtected");
    }

    /** The Users group's name on this machine, which Windows localizes. */
    private function usersName(): string
    {
        return $this->ps("(New-Object Security.Principal.SecurityIdentifier '" . self::USERS . "').Translate([Security.Principal.NTAccount]).Value");
    }

    /** Each Allow entry as "SID rights", sorted, explicit ones or all of them. */
    private function entries(string $path, bool $explicit): string
    {
        $inherited = $explicit ? '$false' : '$true';

        return $this->ps(
            "((Get-Acl -LiteralPath '{$path}').GetAccessRules(\$true, {$inherited}, [System.Security.Principal.SecurityIdentifier])"
            . " | ForEach-Object { \"\$(\$_.IdentityReference.Value) \$(\$_.FileSystemRights)\" } | Sort-Object -Unique) -join '|'",
        );
    }

    /**
     * A new folder in the account's own temporary directory, in Windows' own spelling. A
     * redirected TEMP may sit in a folder every account may rename, which Setup refuses above
     * a folder a data root leads to.
     */
    private function folder(string $name): string
    {
        $this->requireElevatedWindows();

        $root = getenv('LOCALAPPDATA') . '\\Temp\\tabularr-data-root-' . bin2hex(random_bytes(4));
        $this->temporaryDirectories[] = $root;
        $folder = $root . '\\' . $name;
        mkdir($folder, 0777, true);

        return $folder;
    }

    private function requireElevatedWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The script runs under Windows PowerShell.');
        }
        self::$elevated ??= $this->ps('([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)') === 'True';
        if (!self::$elevated) {
            self::markTestSkipped('Handing a folder to Administrators needs an elevated process.');
        }
    }

    /** Runs one PowerShell expression after dot-sourcing the script, and returns its output. */
    private function ps(string $expression): string
    {
        return $this->powerShell(self::SCRIPT, $expression);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }
}
