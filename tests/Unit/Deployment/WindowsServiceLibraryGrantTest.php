<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A new Windows service runs as NetworkService, and its own identity, NT SERVICE\tabularr, can
 * change the local folders config.json names and list each folder above them.
 *
 * The behavioral half runs `deploy/windows/grant-library-folders.ps1` under Windows
 * PowerShell on folders it makes. The wiring half reads the scripts that call it.
 */
final class WindowsServiceLibraryGrantTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;
    use RunsPowerShell;

    private const string HELPER = 'deploy/windows/grant-library-folders.ps1';

    private const string NETWORK_SERVICE = 'S-1-5-20';

    private const string USERS = 'S-1-5-32-545';

    /** NT SERVICE\tabularr, the identity every grant names. */
    private const string SERVICE = 'S-1-5-80-903710829-906727006-437359954-487035435-4215636635';

    protected function tearDown(): void
    {
        $this->removeDirectoryLinks();
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** Only local folders that exist are listed, each once, and a share or a bad config gives none. */
    public function testTheFoldersAreTheLocalLibraryAndSettingsFoldersThatExist(): void
    {
        $root = $this->listedRoot();
        $movies = $root . DIRECTORY_SEPARATOR . 'Movies';
        $trash = $root . DIRECTORY_SEPARATOR . 'Trash';
        mkdir($movies);
        mkdir($trash);
        $this->writeConfig($root, [
            ['name' => 'Movies', 'paths' => [['path' => str_replace('\\', '/', $movies)], ['path' => $movies]]],
            ['name' => 'Shows', 'paths' => [['path' => '//nas/media/Shows'], ['path' => $root . '\\Missing']]],
        ], ['trash_dir' => str_replace('\\', '/', $trash), 'temp_dir' => '', 'db_backup_dir' => '//nas/backups', 'theme' => $movies]);

        self::assertSame($movies . '|' . $trash, $this->call("(Get-TabularrLocalLibraryFolders '{$root}') -join '|'"));

        file_put_contents($root . DIRECTORY_SEPARATOR . 'config.json', '{ not json');
        self::assertSame('', $this->call("(Get-TabularrLocalLibraryFolders '{$root}') -join '|'"));
    }

    /** A folder the service cannot change gets one inheritable Modify entry for it, and only once. */
    public function testAFolderThatRefusesTheAccountIsGrantedModifyOnce(): void
    {
        $root = $this->listedRoot();
        $private = $root . DIRECTORY_SEPARATOR . 'Private';
        mkdir($private);
        $this->protectForCurrentUser($private);
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $private]]]]);

        self::assertSame('False', $this->call("Test-TabularrFolderAllowsModify '{$private}' @('" . self::NETWORK_SERVICE . "')"));
        self::assertSame('Modify ' . $private, $this->grants($root));
        self::assertSame('True', $this->call("Test-TabularrFolderAllowsModify '{$private}' @('" . self::SERVICE . "')"));
        self::assertSame('False', $this->call("Test-TabularrFolderAllowsModify '{$private}' @('" . self::NETWORK_SERVICE . "')"), 'The account itself is granted nothing.');
        self::assertSame('', $this->grants($root));
    }

    /** A folder that already lets every account change it is left as it is. */
    public function testAFolderEveryAccountMayChangeIsLeftAlone(): void
    {
        $root = $this->listedRoot();
        $shared = $root . DIRECTORY_SEPARATOR . 'Shared';
        mkdir($shared);
        $this->protectForCurrentUser($shared, '*S-1-5-11:(OI)(CI)M');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $shared]]]]);

        self::assertSame('', $this->grants($root));
        self::assertSame('False', $this->call("Test-TabularrFolderAllowsModify '{$shared}' @('" . self::NETWORK_SERVICE . "')"));
    }

    /** A folder on a drive's root, whose inherited entry holds generic rights, is left as it is. */
    public function testAFolderThatInheritsGenericRightsFromTheDriveRootIsLeftAlone(): void
    {
        $root = $this->listedRoot();
        $media = $root . DIRECTORY_SEPARATOR . 'Media';
        mkdir($media);
        $this->protectForCurrentUser($media, '*S-1-5-11:M', '*S-1-5-11:(OI)(CI)(IO)(GR,GW,GE,D)');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $media]]]]);

        self::assertSame('', $this->grants($root));
    }

    /** A folder whose Modify entry stops at the folder itself still needs the grant. */
    public function testAFolderWhoseModifyReachesNoFilesIsGranted(): void
    {
        $root = $this->listedRoot();
        $media = $root . DIRECTORY_SEPARATOR . 'Media';
        mkdir($media);
        $this->protectForCurrentUser($media, '*S-1-5-11:M');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $media]]]]);

        self::assertSame('Modify ' . $media, $this->grants($root));
    }

    /**
     * PHP looks each part of a path up in the folder above it, so each folder above that
     * refuses a listing gets List folder and Synchronize on itself alone, nearest first, up to
     * the first folder the service can list. A second run grants nothing.
     */
    public function testEachFolderAboveThatRefusesAListingIsListedOnItselfAlone(): void
    {
        $root = $this->listedRoot();
        $profile = $root . DIRECTORY_SEPARATOR . 'Profile';
        $videos = $profile . DIRECTORY_SEPARATOR . 'Videos';
        $library = $videos . DIRECTORY_SEPARATOR . 'Library';
        mkdir($library, 0777, true);
        $this->protectForCurrentUser($profile);
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $library]]]]);

        self::assertSame("Modify {$library}|List {$videos}|List {$profile}", $this->grants($root));
        foreach ([$videos, $profile] as $parent) {
            self::assertSame('ReadData, Synchronize|None|None', $this->entries($parent), $parent . ' is listed, and nothing below it inherits that.');
        }
        self::assertSame('', $this->entries($root), 'The walk stops at the first folder the service can list.');
        self::assertSame('', $this->grants($root));
    }

    /**
     * The record lists the data root and every folder granted, each once, and the removal takes
     * every entry for the service's identity off each, logs each removal, and leaves other
     * entries alone.
     */
    public function testTheRemovalTakesBackEveryRecordedGrantAndNothingElse(): void
    {
        $root = $this->listedRoot();
        $profile = $root . DIRECTORY_SEPARATOR . 'Profile';
        $library = $profile . DIRECTORY_SEPARATOR . 'Library';
        mkdir($library, 0777, true);
        mkdir($root . DIRECTORY_SEPARATOR . 'logs');
        $this->protectForCurrentUser($profile, '*' . self::NETWORK_SERVICE . ':(OI)(CI)RX');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $library]]]]);
        $record = $root . DIRECTORY_SEPARATOR . 'granted-folders.txt';
        $log = $root . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'install.log';

        $this->call(
            "Add-TabularrFolderRule '{$root}' '" . self::SERVICE . "' 'FullControl' \$true | Out-Null; "
            . "\$granted = @(Grant-TabularrLibraryAccess -Sid '" . self::SERVICE . "' -AccountSid '" . self::NETWORK_SERVICE . "' -DataDir '{$root}' 6>\$null); "
            . "Add-TabularrGrantRecord -Record '{$record}' -Paths (@('{$root}') + @(\$granted | ForEach-Object { \$_.Path })); "
            . "Add-TabularrGrantRecord -Record '{$record}' -Paths @('{$library}'); 'ok'",
        );
        self::assertSame([$root, $library], file($record, FILE_IGNORE_NEW_LINES), 'NetworkService may list Profile, so only the library is granted.');

        $removed = $this->call(
            "(Remove-TabularrServiceGrants -Record '{$record}' -Sid '" . self::SERVICE . "' -LogPrefix '[test]' -LogFile '{$log}' 6>\$null) -join '|'",
        );

        self::assertSame("{$root}|{$library}", $removed);
        self::assertFileDoesNotExist($record);
        self::assertSame('', $this->entries($root));
        self::assertSame('', $this->entries($library));
        self::assertStringContainsString('ReadAndExecute', $this->entries($profile, self::NETWORK_SERVICE), 'Another account\'s entry stays.');
        self::assertSame(
            ["[test] removed the service's access from {$root}", "[test] removed the service's access from {$library}"],
            preg_split('/\R/', trim((string) file_get_contents($log))),
        );
    }

    /**
     * A library folder that is a link is granted where it leads, since a grant on the link
     * reaches nothing in it. The link and the folders above both are listed, and the removal
     * takes back all of it.
     */
    #[DataProvider('directoryLinkKinds')]
    public function testALibraryFolderThatIsALinkIsGrantedWhereItLeads(string $kind): void
    {
        $root = $this->elevatedRoot();
        $links = $root . '\\Links';
        $vault = $root . '\\Vault';
        $target = $vault . '\\Movies';
        mkdir($links);
        mkdir($target, 0777, true);
        $this->protectForCurrentUser($links);
        $this->protectForCurrentUser($vault);
        $link = $links . '\\Movies';
        $this->createDirectoryLink($kind, $target, $link);
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $link]]]]);

        self::assertSame("Modify {$target}|List {$link}|List {$links}|List {$vault}", $this->grants($root));
        self::assertStringContainsString('Modify, Synchronize|ContainerInherit, ObjectInherit', $this->entries($target));
        self::assertSame('ReadData, Synchronize|None|None', $this->entries($link), 'PHP reads the link before it follows it.');
        self::assertSame('', $this->grants($root), 'A second run grants nothing.');

        $record = $root . '\\granted-folders.txt';
        $this->call("Add-TabularrGrantRecord -Record '{$record}' -Paths @('{$target}', '{$link}', '{$links}', '{$vault}'); 'ok'");
        $this->call("Remove-TabularrServiceGrants -Record '{$record}' -Sid '" . self::SERVICE . "' 6>\$null | Out-Null; 'ok'");
        foreach ([$target, $link, $links, $vault] as $folder) {
            self::assertSame('', $this->entries($folder), $folder . ' keeps an entry for the service.');
        }
    }

    /** What the link itself allows says nothing about the folder it leads to. */
    public function testALinkEveryAccountMayChangeDoesNotHideAFolderThatRefusesTheService(): void
    {
        $root = $this->elevatedRoot();
        $shared = $root . '\\Shared';
        $target = $root . '\\Private';
        mkdir($shared);
        mkdir($target);
        $this->protectForCurrentUser($shared, '*S-1-5-11:(OI)(CI)M');
        $this->protectForCurrentUser($target);
        $this->createDirectoryLink('junction', $target, $shared . '\\hop');
        $this->createDirectoryLink('junction', $shared . '\\hop', $shared . '\\Movies');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $shared . '\\Movies']]]]);

        self::assertSame('Modify ' . $target, $this->grants($root));
        self::assertSame('', $this->grants($root), 'A second run grants nothing.');
    }

    /** The folders above the one a link leads to are listed, when the link is a folder above the library. */
    public function testALibraryBelowALinkListsTheFoldersAboveWhereItLeads(): void
    {
        $root = $this->elevatedRoot();
        $vault = $root . '\\Vault';
        mkdir($vault . '\\Movies', 0777, true);
        $this->protectForCurrentUser($vault);
        $this->createDirectoryLink('junction', $vault, $root . '\\Media');
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [['path' => $root . '\\Media\\Movies']]]]);

        self::assertSame("Modify {$vault}\\Movies|List {$vault}", $this->grants($root));
    }

    /**
     * A standard account chose where its link leads, so nothing is granted through one, whether
     * the link is the library folder or above it. A folder the service can already change
     * needs no grant and no warning.
     */
    public function testNothingIsGrantedThroughAStandardAccountsLink(): void
    {
        $root = $this->elevatedRoot();
        foreach (['Victim\\below', 'Open'] as $folder) {
            mkdir($root . '\\' . $folder, 0777, true);
        }
        $this->protectForCurrentUser($root . '\\Victim');
        $this->protectForCurrentUser($root . '\\Open', '*S-1-5-11:(OI)(CI)M');
        foreach (['Planted' => 'Victim', 'Harmless' => 'Open'] as $name => $target) {
            $this->createDirectoryLink('junction', $root . '\\' . $target, $root . '\\' . $name);
            $this->call("& icacls.exe '{$root}\\{$name}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        }
        $this->writeConfig($root, [['name' => 'Movies', 'paths' => [
            ['path' => $root . '\\Planted'], ['path' => $root . '\\Planted\\below'], ['path' => $root . '\\Harmless'],
        ]]]);

        $output = $this->call("(Grant-TabularrLibraryAccess -Sid '" . self::SERVICE . "' -AccountSid '" . self::NETWORK_SERVICE . "' -DataDir '{$root}' 6>&1) -join '|'");

        $because = ", because it leads through links a standard account made: {$root}\\Planted (" . self::USERS . ')';
        self::assertStringContainsString("granted nothing for {$root}\\Planted{$because}", $output);
        self::assertStringContainsString("granted nothing for {$root}\\Planted\\below{$because}", $output);
        self::assertStringNotContainsString('Harmless', $output);
        foreach (['Victim', 'Victim\\below', 'Planted', 'Open', 'Harmless'] as $folder) {
            self::assertSame('', $this->entries($root . '\\' . $folder), $folder . ' was granted.');
        }
    }

    /** setup.exe registers a new service on NetworkService and keeps the account of one it kept. */
    public function testANewServiceRunsAsNetworkServiceAndAKeptOneKeepsItsAccount(): void
    {
        $script = $this->read('deploy/windows/installer/post-install.ps1');

        self::assertStringContainsString("\$NewServiceAccount = 'NT AUTHORITY\\NetworkService'", $script);
        self::assertStringContainsString(
            "\$accountArgs = @('-KeepServiceAccount')\n    if (\$MoveServiceAccount -or -not (Test-ServiceStillRegistered)) {\n        \$accountArgs = @('-ServiceAccount', \$NewServiceAccount)\n    }",
            $script,
        );
        self::assertStringContainsString('-DataDir $DataDir @accountArgs @controlArgs', $script);
    }

    /**
     * Setup offers a person the move of a LocalSystem service once, and a silent run moves it
     * only when /SERVICEACCOUNT=NetworkService asks.
     */
    public function testAKeptLocalSystemServiceIsOfferedTheMoveOnce(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        preg_match('/function ServiceAccountOfferApplies\(\): Boolean;\nbegin\n(?<body>.*?)\nend;/s', $iss, $matches);
        $applies = (string) ($matches['body'] ?? '');
        self::assertStringContainsString('(not WizardSilent)', $applies, 'A silent run has nobody to offer the move to.');
        self::assertStringContainsString("(ServiceAccountOfferAnswer = '')", $applies, 'The offer is made once.');
        self::assertStringContainsString("(CompareText(RegisteredServiceAccount(), 'LocalSystem') = 0)", $applies);
        self::assertStringContainsString('ShapeIsService()', $applies);

        self::assertStringContainsString("ServiceAccountOfferAnswer := GetPreviousData('ServiceAccountOffer', '');", $iss);
        self::assertStringContainsString("SetPreviousData(PreviousDataKey, 'ServiceAccountOffer', ServiceAccountOfferAnswer);", $iss);
        self::assertStringContainsString("MoveServiceAccount := ServiceAccountMoveRequested();", $iss);
        self::assertStringContainsString(
            "if ServiceAccountOfferApplies() then\n      OfferServiceAccountMove();\n    ExamineTools();",
            $iss,
        );
        self::assertStringContainsString(
            "if ShapeIsService() and MoveServiceAccount then\n    Params := Params + ' -MoveServiceAccount';",
            $iss,
        );
        self::assertStringContainsString('[switch] $MoveServiceAccount,', $this->read('deploy/windows/installer/post-install.ps1'));
    }

    /**
     * install-service.ps1 grants the data root and then the folders to the service's own
     * identity, for every account but LocalSystem, records each, and protects a password
     * manifest for that identity.
     */
    public function testInstallServiceGrantsEveryFolderToTheServiceIdentity(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        self::assertStringContainsString(". (Join-Path \$PSScriptRoot 'grant-library-folders.ps1')", $script);
        self::assertStringContainsString('$serviceSid = Get-TabularrServiceSid', $script);
        $dataRootAt = strpos($script, "Add-TabularrFolderRule \$dataRootFolder \$serviceSid 'FullControl' \$true");
        $librariesAt = strpos($script, 'Grant-TabularrLibraryAccess -Sid $serviceSid -AccountSid ([string] $accountSid) -DataDir $DataDir');
        $recordAt = strpos($script, 'Add-TabularrGrantRecord -Record $grantRecord -Paths ($dataRootFolders +');
        $startAt = strpos($script, "Write-Log 'starting'");
        self::assertIsInt($dataRootAt);
        self::assertIsInt($librariesAt);
        self::assertIsInt($recordAt);
        self::assertIsInt($startAt);
        self::assertLessThan($librariesAt, $dataRootAt);
        self::assertLessThan($recordAt, $librariesAt);
        self::assertLessThan($startAt, $recordAt, 'The service must reach its folders before it starts.');
        self::assertStringContainsString("if (\$accountSid -ne 'S-1-5-18') {", $script);
        $protectAt = strpos($script, "Protect-Manifest \$manifest ('*' + \$serviceSid)");
        self::assertIsInt($protectAt);
        self::assertLessThan($protectAt, (int) strpos($script, "\nEnable-TabularrServiceSid\n"), 'icacls names the identity only once the service is registered.');
        self::assertStringNotContainsString('Grant-TabularrDataRootAccess', $script, 'No grant goes to the account itself.');
    }

    /** A grant and a removal name the service's SID before Windows can, which icacls refuses. */
    public function testAGrantNamesTheServiceSidBeforeWindowsCan(): void
    {
        $folder = $this->listedRoot();

        self::assertSame('', $this->call("Add-TabularrFolderRule '{$folder}' '" . self::SERVICE . "' 'ListDirectory' \$false"));
        self::assertSame('ReadData, Synchronize|None|None', $this->entries($folder));
        self::assertSame('', $this->call("Remove-TabularrFolderRules '{$folder}' '" . self::SERVICE . "'"));
        self::assertSame('', $this->entries($folder));
    }

    /** Removing the service, by a shape switch or an uninstall, takes back every recorded grant. */
    public function testRemovingTheServiceTakesBackItsGrants(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        self::assertStringContainsString("\$grantRecord = Join-Path \$ServiceDir 'granted-folders.txt'", $script);
        self::assertSame(2, substr_count($script, "    Remove-ServiceGrants\n"), 'Both -Uninstall paths, with a service and without one.');
        self::assertLessThan(
            (int) strpos($script, "if (\$state -eq 'pending-reboot') {"),
            (int) strpos($script, "Stop-InstallProcesses\n    # The service is stopped"),
        );
        self::assertStringContainsString("-LogFile \$logFile", $script, 'An uninstall has no transcript, so each removal goes to install.log.');
        self::assertStringContainsString(
            'Type: filesandordirs; Name: "{app}\deploy\windows\service"',
            $this->read('deploy/windows/installer/tabularr.iss'),
            'The record goes with the service folder once the removal has read it.',
        );
    }

    /** Each grant Grant-TabularrLibraryAccess makes for the service, as "<Grant> <Path>", joined by "|". */
    private function grants(string $root): string
    {
        return $this->call(
            "(@(Grant-TabularrLibraryAccess -Sid '" . self::SERVICE . "' -AccountSid '" . self::NETWORK_SERVICE . "' -DataDir '{$root}' 6>\$null) | ForEach-Object { \$_.Grant + ' ' + \$_.Path }) -join '|'",
        );
    }

    /** The folder's own explicit entries for one SID, as "rights|inheritance|propagation". */
    private function entries(string $folder, string $sid = self::SERVICE): string
    {
        return $this->call(
            "((Get-Acl -LiteralPath '{$folder}').GetAccessRules(\$true, \$false, [System.Security.Principal.SecurityIdentifier]) "
            . "| Where-Object { \$_.IdentityReference.Value -eq '{$sid}' } "
            . "| ForEach-Object { [string] \$_.FileSystemRights + '|' + [string] \$_.InheritanceFlags + '|' + [string] \$_.PropagationFlags }) -join ';'",
        );
    }

    /** A new folder in Windows' own spelling, which only an elevated process may fill with another account's links. */
    private function elevatedRoot(): string
    {
        $elevated = $this->call('([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)');
        if ($elevated !== 'True') {
            self::markTestSkipped('An administrator\'s link needs an elevated process.');
        }

        return $this->listedRoot();
    }

    /**
     * A new folder the service can list, in Windows' own spelling. The temporary folder of a
     * person lies in their profile, which refuses the service, and the walk up from a library
     * would go on past this folder into that profile.
     */
    private function listedRoot(): string
    {
        $root = $this->windowsSpelling($this->createTemporaryDirectory('library-grant'));
        $this->protectForCurrentUser($root, '*S-1-5-11:(OI)(CI)RX');

        return $root;
    }

    private function windowsSpelling(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * @param list<array{name: string, paths: list<array{path: string}>}> $libraries
     * @param array<string, string> $globalConfig
     */
    private function writeConfig(string $root, array $libraries, array $globalConfig = []): void
    {
        $config = ['global_config' => (object) $globalConfig, 'libraries' => $libraries];
        file_put_contents($root . DIRECTORY_SEPARATOR . 'config.json', json_encode($config, JSON_THROW_ON_ERROR));
    }

    /** Leaves the folder with no inherited entries, the current user's full control, and each of $extra. */
    private function protectForCurrentUser(string $folder, string ...$extra): void
    {
        $grant = '';
        foreach ($extra as $entry) {
            $grant .= " /grant '{$entry}'";
        }
        $this->call("& icacls.exe '{$folder}' /inheritance:r /grant \"\$(whoami):(OI)(CI)F\"{$grant} /C /Q | Out-Null; 'ok'");
    }

    /** Runs one PowerShell expression after dot-sourcing the helper, and returns its output. */
    private function call(string $expression): string
    {
        return $this->powerShell(self::HELPER, $expression);
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($contents);

        return $contents;
    }
}
