<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Backup\BackupRunLock;
use App\Backup\RestoreLock;
use App\Config\AppDataRoot;
use App\Config\Deployment\MercureHistoryReset;
use App\Config\Deployment\PortChangeNotice;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationRunnerStartClaim;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Files\SilentShares;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Lifecycle\StopRecord;
use App\Core\Logging\LogOrigin;
use App\ImageCache\PosterFetchLane;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Scanner\ScanWalkRecord;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaTable\OnlinePresets\OnlinePresetTurn;
use App\Notifications\NotificationSenderLock;
use App\Streaming\HlsOutputDuty;
use App\Tasks\Scripts\ScriptTaskProbeRun;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\ToolPackage;
use App\Updates\WindowsTrayUpdate;
use App\Web\PresetBrowser\LibraryDrawTurn;
use App\Web\Security\ApiTokenFingerprint;
use App\Web\Security\KnownBrowser;
use App\Web\Security\LoginFormToken;
use App\Web\Security\LoopbackRelaySighting;
use App\Web\Security\PlainHttpVisitorSighting;
use App\Web\Security\PresetSourceSeal;
use App\Web\Security\RefusedHostNames;
use App\Web\Security\UntrustedProxySighting;
use App\Web\Services\ChangedFolderScanLock;
use App\Web\Services\CliViewerTurn;
use App\Web\Setup\AddressCheckCode;
use App\Web\Setup\WebhookPortMoveLock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Deployment\LocksDataRoots;
use Tests\Support\ReadsConstants;

/**
 * Deleting all data on Windows deletes what Tabularr stored, also where a link of the data root
 * or of one of its own folders leads, follows no other link, and names what it left.
 *
 * It runs `deploy/windows/installer/delete-data-root.ps1`, which Setup and the uninstaller run,
 * on data roots it makes. It reads the file name of every class under src that keeps a file in the
 * data root, so the check runs it for a changed class that declares one.
 */
#[ReadsConstants('src', 'FILE_NAME', 'DEFAULT_FILE_NAME', 'DB_FILE_NAME', 'KEY_FILE')]
final class WindowsDataDeletionTest extends TestCase
{
    use LocksDataRoots;

    private const string DELETE_SCRIPT = 'deploy/windows/installer/delete-data-root.ps1';

    /** A log line as the app writes one, which makes a log in a shared folder Tabularr's. */
    private const string LOG_LINE = "[INFO] 2026-11-23 10:00:00.000 -08:00 [boot] started\n";

    /** Everything Tabularr stores goes, with the data root, and nothing is reported. */
    public function testADataRootOfTabularrsOwnFilesIsDeletedWhole(): void
    {
        $root = $this->filledRoot('whole');
        $this->ps("Set-ItemProperty -LiteralPath '{$root}\\config.json' -Name IsReadOnly -Value \$true; 'ok'");

        [$code, $left] = $this->deleteInItsOwnProcess($root);

        self::assertSame('', $left);
        self::assertSame(0, $code);
        self::assertDirectoryDoesNotExist($root);
    }

    /**
     * Every folder Tabularr keeps its tools in goes, with what an install left in staging and the
     * parts of downloads that stopped, for every package and model Tabularr installs and for a
     * package a later version adds, so a new tool is never left behind.
     */
    public function testEveryToolFolderAndKeptDownloadIsDeleted(): void
    {
        $root = $this->folder('tools') . '\\Tabularr';
        $this->file($root . '\\config.json', '{}');
        $tools = $root . '\\' . basename(ManagedToolPaths::root());
        $packages = [...array_map(static fn(ToolPackage $package): string => $package->value, ToolPackage::cases()), 'a_later_tool'];
        foreach ($packages as $package) {
            $this->file($tools . '\\' . $package . '\\' . ManagedToolPaths::MARKER_FILE, '{}');
            $this->file($tools . '\\' . $package . '\\bin\\' . $package . '.exe', 'x');
            $this->file($tools . '\\' . basename(ManagedToolPaths::stagingRoot()) . '\\' . $package . '-0a1b2c3d4e5f\\unpacked\\file.bin', 'x');
            $this->file($tools . '\\' . basename(ManagedToolPaths::stagingRoot()) . '\\' . $package . '-replaced-0a1b2c3d4e5f\\.installed.json', '{}');
            $this->file($tools . '\\' . basename(ManagedToolPaths::downloadsRoot()) . '\\' . $package . '-' . str_repeat('c3', 32) . '.part', 'x');
            $this->file($tools . '\\' . basename(ManagedToolPaths::downloadsRoot()) . '\\' . $package . '-' . str_repeat('d4', 32) . '.tar.xz', 'x');
        }
        $this->file($tools . '\\' . basename(ManagedToolPaths::downloadsRoot()) . '\\.lock', '');
        $models = $tools . '\\' . basename(OcrModels::directory());
        foreach ((new OcrModelCatalog())->all() as $model) {
            $this->file($models . '\\' . $model->fileName(), 'x');
            $this->file($tools . '\\' . basename(ManagedToolPaths::downloadsRoot()) . '\\' . basename($model->download()->package->value) . '-' . $model->download()->sha256 . '.part', 'x');
        }
        $this->file($tools . '\\' . basename(ManagedToolPaths::stagingRoot()) . '\\' . basename(OcrModels::directory()) . '-0a1b2c3d4e5f\\eng.traineddata', 'x');

        self::assertSame([0, ''], $this->delete($root));
        self::assertDirectoryDoesNotExist($root);
    }

    /**
     * The runtime files whose names no `FILE_NAME` constant holds go too: the folder count locks in
     * the runtime folder and in its shared sets, the scan walk records, the cache of the task
     * definitions, and the files the service and the tray icons trade an update through.
     */
    public function testTheLocksTheRecordsTheCacheAndTheTrayFilesOfTheRuntimeFolderGo(): void
    {
        $root = $this->folder('runtime-names') . '\\Tabularr';
        $this->file($root . '\\config.json', '{}');
        $runtime = $root . '\\runtime';
        $token = str_repeat('ab', 16);
        $tray = $runtime . '\\updates\\' . WindowsTrayUpdate::FOLDER;
        foreach ([
            $runtime . '\\folder-count-71.lock', $runtime . '\\shared-sets\\folder-count-246.lock',
            $runtime . '\\' . ScanWalkRecord::DIRECTORY . '\\4120.json',
            $runtime . '\\task-definitions-45808be219ed.ser', $runtime . '\\task-definitions-45808be219ed.ser.0a1b2c3d.tmp',
            $tray . '\\' . WindowsTrayUpdate::REQUEST, $tray . '\\' . WindowsTrayUpdate::REQUEST . '.new',
            $tray . '\\claim-' . $token . '.txt', $tray . '\\answer-' . $token . '-1-S-1-5-21-1004336348-1177238915-682003330-1001.txt',
        ] as $path) {
            $this->file($path, 'x');
        }

        self::assertSame([0, ''], $this->delete($root));
        self::assertDirectoryDoesNotExist($root);
    }

    /** A folder of the tools folder without a record of Tabularr's install, and a file in the models folder of another kind, stay. */
    public function testAToolFolderTabularrDidNotInstallStays(): void
    {
        $root = $this->folder('tools-foreign') . '\\Tabularr';
        $this->file($root . '\\config.json', '{}');
        $this->file($root . '\\tools\\mine\\notes.txt', 'x');
        $this->file($root . '\\tools\\tessdata\\notes.txt', 'x');

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertFileExists($root . '\\tools\\mine\\notes.txt');
        self::assertFileExists($root . '\\tools\\tessdata\\notes.txt');
        self::assertStringContainsString('tools\\mine', $left);
        self::assertStringContainsString('tools\\tessdata', $left);
    }

    public function testADataRootThatDoesNotExistIsNothingLeft(): void
    {
        self::assertSame([0, ''], $this->delete($this->folder('none') . '\\Tabularr'));
    }

    /** A file Tabularr did not make stays with the folders above it and is named. */
    public function testAFileTabularrDidNotMakeStaysAndIsNamed(): void
    {
        $root = $this->filledRoot('foreign');
        $foreign = [
            'notes.txt',
            'config.json.mine',
            'databases\\other.db',
            'databases\\tabularr.db.copy',
            'logs\\vendor.log',
            'logs\\install.log',
            'backups\\family.db.gz',
            'cache\\mine.jpg',
            'cache\\artwork\\holiday.jpg',
            'temp\\4120\\letter.txt',
            'temp\\holiday.srt',
            'exports\\budget.csv',
            'runtime\\my-script.ps1',
            'tasks\\MyTask.php',
            'scripts\\notify.cmd',
            'tools\\ffmpeg-custom.exe',
        ];
        foreach ($foreign as $file) {
            $this->file($root . '\\' . $file, "mine\n");
        }
        // A folder Tabularr unpacked no tool into, and one of the user's own.
        $this->file($root . '\\tools\\mkvtoolnix\\mkvmerge.exe', "mine\n");
        unlink($root . '\\tools\\mkvtoolnix\\.installed.json');
        $this->file($root . '\\holiday\\2026\\beach.mkv', "mine\n");

        [$code, $left] = $this->deleteInItsOwnProcess($root);

        self::assertSame(3, $code);
        $expected = [...array_map(static fn(string $file): string => $root . '\\' . $file, $foreign), $root . '\\tools\\mkvtoolnix', $root . '\\holiday'];
        sort($expected);
        $lines = explode("\n", $left);
        sort($lines);
        self::assertSame($expected, $lines);
        foreach ($foreign as $file) {
            self::assertFileExists($root . '\\' . $file);
        }
        self::assertFileExists($root . '\\holiday\\2026\\beach.mkv');
        self::assertFileExists($root . '\\tools\\mkvtoolnix\\mkvmerge.exe');
        self::assertFileDoesNotExist($root . '\\config.json');
        self::assertFileDoesNotExist($root . '\\databases\\tabularr.db');
        self::assertFileDoesNotExist($root . '\\logs\\app.log');
        self::assertDirectoryDoesNotExist($root . '\\tools\\ffmpeg');
        self::assertDirectoryDoesNotExist($root . '\\runtime\\sessions');
    }

    /** A folder that keeps many files of somebody else's is named once. */
    public function testManyFilesLeftInOneFolderAreNamedByTheFolder(): void
    {
        $root = $this->filledRoot('many');
        for ($i = 1; $i <= 6; $i++) {
            $this->file($root . '\\databases\\other-' . $i . '.db', "mine\n");
        }

        [$code, $left] = $this->delete($root);

        self::assertSame([3, $root . '\\databases (6 files and folders Tabularr did not make)'], [$code, $left]);
    }

    /** A data root that is an administrator's link, with a linked folder of its own, goes with both. */
    public function testWhatTabularrStoredBehindItsOwnLinksIsDeleted(): void
    {
        $landing = $this->filledRoot('behind');
        $databases = $this->folder('behind-drive') . '\\TabularrDatabases';
        rename($landing . '\\databases', $databases);
        $this->administratorsJunction($landing . '\\databases', $databases);
        $sessions = $this->folder('behind-drive') . '\\TabularrSessions';
        rename($landing . '\\runtime\\sessions', $sessions);
        $this->administratorsJunction($landing . '\\runtime\\sessions', $sessions);
        $this->markClosed($landing);
        $root = $this->folder('behind-programdata') . '\\Tabularr';
        $this->administratorsJunction($root, $landing);
        [$closed, $report] = $this->close($root);
        self::assertSame(0, $closed, $report);
        self::assertSame(2, substr_count($report, ' in the data root is a link to '), $report);

        [$code, $left] = $this->delete($root);

        self::assertSame([0, ''], [$code, $left]);
        foreach ([$root, $landing, $databases, $sessions] as $gone) {
            self::assertFalse(is_dir($gone) || is_link($gone), $gone);
        }
    }

    /** The folder a link leads to keeps what is not Tabularr's, and so the link stays too. */
    public function testAFolderALinkLeadsToKeepsWhatIsNotTabularrs(): void
    {
        [$root, $databases, $shared] = $this->dataRootWithAnInnerLink('shared');
        $this->file($shared . '\\sonarr.db', "mine\n");

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertSame([
            $shared . '\\below',
            $shared . '\\sonarr.db',
            $databases . ' (a link to ' . $shared . ')',
        ], explode("\n", $left));
        self::assertFileExists($shared . '\\sonarr.db');
        self::assertDirectoryExists($shared . '\\below');
        self::assertFileDoesNotExist($shared . '\\tabularr.db');
        self::assertFileDoesNotExist($root . '\\config.json');
    }

    /** A standard account's link is not followed, whatever its name, and what it names keeps every file. */
    public function testAStandardAccountsLinkIsNotFollowed(): void
    {
        $root = $this->filledRoot('planted');
        $victim = $this->filledRoot('planted-victim');
        $before = $this->targetState($victim);
        $planted = [$root . '\\backups', $root . '\\stuff', $root . '\\temp\\4120\\deep', $root . '\\tools\\ffmpeg\\deep', $root . '\\runtime\\php\\opcache', $root . '\\scripts\\shared'];
        unlink($root . '\\backups\\backup_v0.1.0.1234-beta_20261123_101112.db.gz');
        rmdir($root . '\\backups');
        array_push($this->junctions, ...$planted);
        $links = implode(', ', array_map(static fn(string $link): string => "'" . $link . "'", $planted));
        $this->ps("foreach (\$link in {$links}) { New-Item -ItemType Junction -Path \$link -Target '{$victim}' | Out-Null; & icacls.exe \$link /setowner '*" . self::USERS . "' /L /C /Q | Out-Null }; 'ok'");

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertSame($before, $this->targetState($victim), 'The deletion reached the folder a planted link names.');
        foreach ($planted as $link) {
            self::assertMatchesRegularExpression('/^' . preg_quote($link, '/') . ' \((a link, which was|a standard account made this link, so it was) not followed\)$/m', $left);
            self::assertDirectoryExists($link);
        }
        self::assertStringContainsString($root . '\\backups (a standard account made this link, so it was not followed)', $left);
        self::assertFileDoesNotExist($root . '\\config.json');
        self::assertFileDoesNotExist($root . '\\databases\\tabularr.db');
    }

    /** A link of Tabularr's own that a standard account's link carries on is not followed either. */
    public function testALinkThroughAStandardAccountsLinkIsNotFollowed(): void
    {
        $victim = $this->filledRoot('hop-victim');
        $hop = $this->folder('hop-drive') . '\\hop';
        $this->junction($hop, $victim);
        $this->ps("& icacls.exe '{$hop}' /setowner '*" . self::USERS . "' /L /C /Q | Out-Null; 'ok'");
        $root = $this->folder('hop-programdata') . '\\Tabularr';
        $this->administratorsJunction($root, $hop);
        $before = $this->targetState($victim);

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertSame($root . ' (it leads through a link a standard account made, so it was not followed)', $left);
        self::assertSame($before, $this->targetState($victim));
    }

    /**
     * A folder Setup did not close may be one other programs use, so only names of Tabularr's alone
     * go there: a log of another program, rotated or with a first line like Tabularr's, another
     * program's backup, and a database folder without Tabularr's own all stay.
     */
    public function testAFolderSetupDidNotCloseLosesOnlyNamesOfTabularrsAlone(): void
    {
        $root = $this->filledRoot('unclosed');
        $drive = $this->folder('unclosed-drive');
        $foreign = [];
        foreach (['logs', 'backups', 'databases', 'cache', 'temp', 'runtime'] as $folder) {
            rename($root . '\\' . $folder, $drive . '\\' . $folder);
            $this->administratorsJunction($root . '\\' . $folder, $drive . '\\' . $folder);
        }
        foreach ([
            'logs\\nginx.log.20261123-101112' => 'mine', 'logs\\otherapp.log' => "[INFO] 2026-11-23 10:00:00 started\n",
            'logs\\otherapp2.log' => self::LOG_LINE, 'backups\\nextcloud-2026.11.23.db.gz' => 'mine', 'databases\\sonarr.db' => 'mine',
        ] as $file => $contents) {
            $this->file($drive . '\\' . $file, $contents);
            $foreign[] = $drive . '\\' . $file;
        }

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        foreach ($foreign as $file) {
            self::assertFileExists($file);
            self::assertStringContainsString($file, $left);
        }
        foreach (['logs\\app.log', 'backups\\backup_v0.1.0.1234-beta_20261123_101112.db.gz', 'databases\\tabularr.db', 'databases\\runtime.db'] as $gone) {
            self::assertFileDoesNotExist($drive . '\\' . $gone);
        }
        foreach (['cache', 'temp', 'runtime'] as $folder) {
            self::assertDirectoryExists($drive . '\\' . $folder);
            self::assertStringContainsString($root . '\\' . $folder . ' (a link to ' . $drive . '\\' . $folder . ', which Setup did not close, so it was not followed)', $left);
        }
    }

    /** A link another account may change leads where that account says, whoever made it. */
    public function testALinkAnotherAccountMayChangeIsNotFollowed(): void
    {
        [$root, $databases, $landing] = $this->dataRootWithAnInnerLink('changeable');
        $this->ps("& icacls.exe '{$databases}' /grant '*" . self::USERS . ":(WA)' /L /C /Q | Out-Null; 'ok'");

        [$code, $left] = $this->delete($root);

        self::assertSame([3, $databases . ' (a link to ' . $landing . ', which Setup did not close, so it was not followed)'], [$code, $left]);
        self::assertFileExists($landing . '\\tabularr.db');
    }

    /** A folder of other databases is not Tabularr's because one of them has a name like it. */
    public function testADatabaseFolderWithoutTabularrsOwnIsLeftAlone(): void
    {
        [$root, , $landing] = $this->dataRootWithAnInnerLink('no-database');
        rename($landing . '\\tabularr.db', $landing . '\\runtime.db');

        [$code, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertStringContainsString($landing, $left);
        self::assertFileExists($landing . '\\runtime.db');
    }

    /** The log names of the deletion are the ones the app's processes write. */
    public function testTheDeletionKnowsEveryProcesssLog(): void
    {
        preg_match('/\$TabularrLogNames = @\((.*?)\)\n/s', $this->read(self::DELETE_SCRIPT), $names);
        preg_match_all("/'([a-z_-]+)'/", $names[1] ?? '', $known);

        self::assertSame([], array_values(array_diff(array_map(static fn(string $name): string => basename($name, '.log'), LogOrigin::APPLICATION_NAMES), $known[1])));
    }

    /**
     * A class that keeps one file in the data root names it in a `FILE_NAME` or a `KEY_FILE` constant, and the deletion
     * knows each of those names, so a file a later change adds is not left behind and reported as a file
     * that Tabularr did not make.
     */
    public function testTheDeletionKnowsEveryFileAClassNamesInTheDataRoot(): void
    {
        // The kinds a class's own file is kept in: the data root itself, its databases folder, and its runtime folder.
        $script = $this->read(self::DELETE_SCRIPT);
        $patterns = [];
        foreach (['root', 'database', 'runtime'] as $kind) {
            self::assertSame(1, preg_match("/^    {$kind} = @\{.*?Files = ((?:'[^'\\n]*'(?:\s*\+\s*)?)+)/ms", $script, $files), $kind);
            preg_match_all("/'([^'\\n]*)'/", $files[1] ?? '', $parts);
            $patterns[] = '~^(' . implode('', $parts[1]) . ')$~';
        }

        // A file kept beside the media, never in the data root.
        $elsewhere = ['.plexmatch'];
        $unknown = [];
        $source = dirname(__DIR__, 3) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/const string (?:(?:DEFAULT_|DB_)?FILE_NAME|KEY_FILE) = '([^']+)'/", (string) file_get_contents($file->getPathname()), $names);
            foreach ($names[1] as $name) {
                $known = in_array($name, $elsewhere, true);
                foreach ($patterns as $pattern) {
                    $known = $known || preg_match($pattern, $name) === 1;
                }
                if (!$known) {
                    $unknown[] = $name . ' (' . $file->getFilename() . ')';
                }
            }
        }

        self::assertSame([], $unknown, 'Add each name to the kind of its folder in $TabularrDataKinds, and one file of it to filledRoot().');
    }

    /** A symbolic link to a file stays with the file it names. */
    public function testASymbolicLinkToAFileStays(): void
    {
        $root = $this->filledRoot('symlink');
        $elsewhere = $this->folder('symlink-elsewhere') . '\\tabularr.db';
        rename($root . '\\databases\\tabularr.db', $elsewhere);
        $this->ps("New-Item -ItemType SymbolicLink -Path '{$root}\\databases\\tabularr.db' -Target '{$elsewhere}' | Out-Null; 'ok'");

        [$code, $left] = $this->delete($root);

        self::assertSame([3, $root . '\\databases\\tabularr.db (a link, which was not followed)'], [$code, $left]);
        self::assertFileExists($elsewhere);
        $this->ps("Remove-Item -LiteralPath '{$root}\\databases\\tabularr.db' -Force; 'ok'");
    }

    /** A folder swapped for a link once it was checked is not opened, and neither is a moved one. */
    public function testAFolderSwappedSinceTheCheckIsNotOpened(): void
    {
        $root = $this->filledRoot('swapped');
        $victim = $this->filledRoot('swapped-victim');
        $parent = $this->folder('swapped-parent');
        $this->junction($parent . '\\moved', dirname($victim));
        $open = fn(string $path, string $landing): string => $this->ps(
            "\$null = 0; . '" . dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT . "'; if (-not ('TabularrDataFolder' -as [type])) { Add-Type -TypeDefinition \$TabularrDataFolderSource }; "
            . "try { [TabularrDataFolder]::Open('{$path}', '{$landing}').Dispose(); 'opened' } catch { \$_.Exception.InnerException.Message }",
        );

        self::assertSame('opened', $open($root, $root));
        $through = $parent . '\\moved\\' . basename($victim);
        self::assertSame('it leads to another folder now', $open($through, $through));
        self::assertSame('it is not a plain folder', $open($parent . '\\moved', $parent . '\\moved'));
    }

    /** A file that is held open is named with the reason, and the rest goes. */
    public function testAFileHeldOpenIsNamedWithTheReason(): void
    {
        $root = $this->filledRoot('held');
        $held = $root . '\\databases\\tabularr.db';
        $this->powerShellSession()->run("\$global:TabularrHeld = [IO.File]::Open('{$held}', 'Open', 'Read', 'Read')");

        try {
            [$code, $left] = $this->delete($root);
        } finally {
            $this->powerShellSession()->run('if ($null -ne $global:TabularrHeld) { $global:TabularrHeld.Dispose(); $global:TabularrHeld = $null }');
        }

        self::assertSame(3, $code);
        self::assertMatchesRegularExpression('/^' . preg_quote($held, '/') . ' \(.+\)$/', $left);
        self::assertFileExists($held);
        self::assertFileDoesNotExist($root . '\\config.json');
        self::assertFileDoesNotExist($root . '\\databases\\runtime.db');
    }

    /** A folder the settings keep outside the data root is the user's, and is named. */
    public function testAFolderTheSettingsNameElsewhereIsNamed(): void
    {
        $root = $this->filledRoot('elsewhere-root');
        $databases = $this->folder('elsewhere-databases');
        $this->file($databases . '\\tabularr.db', "db\n");
        $inside = $root . '\\databases';
        file_put_contents($root . '\\config.json', (string) json_encode(['global_config' => [
            'db_dir' => str_replace('\\', '/', $databases), 'db_backup_dir' => $inside, 'trash_dir' => 'Q:/not-here', 'log_dir' => '',
        ]]));

        [$code, $left] = $this->delete($root);

        self::assertSame([3, $databases . ' (the settings have Tabularr use this folder outside its data folder)'], [$code, $left]);
        self::assertFileExists($databases . '\\tabularr.db');
        self::assertDirectoryDoesNotExist($root);
    }

    /** Every folder the app keeps in its data root is one the deletion knows, on every platform's list. */
    public function testTheDeletionKnowsEveryFolderOfTheDataRoot(): void
    {
        $script = $this->read(self::DELETE_SCRIPT);
        preg_match('/    root = @\{.*?Own = @\{(.*?)\n        \}/s', $script, $own);
        preg_match_all("/([a-z-]+)'? = '[a-z]+'/", $own[1] ?? '', $folders);
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        preg_match("/^KNOWN_DATA_ROOT_CHILDREN='([^']+)'$/m", $entrypoint, $known);
        $expected = array_values(array_diff(explode(' ', $known[1] ?? ''), ['config.json', 'claim-code.txt', '.config', '.local']));
        $actual = $folders[1];
        sort($expected);
        sort($actual);

        self::assertSame($expected, $actual);
        self::assertSame(['tasks', 'scripts'], AppDataRoot::HAND_FILLED_FOLDERS);
        self::assertStringContainsString("tasks = 'empty'; scripts = 'empty'", $script, 'The user fills these by hand, so a file in one is never deleted.');
    }

    /** Setup and the uninstaller both end in the script, and neither deletes a tree by itself. */
    public function testSetupAndTheUninstallerRunTheScript(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringNotContainsString('DelTree(', $iss);
        self::assertSame(2, substr_count($iss, "LeftData := DeleteStoredData(ExpandConstant('{tmp}'));"));
        self::assertStringContainsString('DestName: "setup-delete-data-root.ps1"; Flags: dontcopy noencryption', $iss);
        self::assertMatchesRegularExpression(
            "/if CurUninstallStep = usUninstall then\n  begin\n.*?delete-data-root\\.ps1', ExpandConstant\\('\\{tmp\\}\\\\setup-delete-data-root\\.ps1'\\), False\\);\n  end;\n  if CurUninstallStep = usPostUninstall then/s",
            $iss,
            'The uninstaller copies the script before the program files go and runs it after.',
        );
        self::assertMatchesRegularExpression(
            "/if GetArrayLength\\(LeftData\\) = 0 then\n\\s*MsgBox\\('\\{#AppName\\} has been removed, with everything it stored in ' \\+ DataRoot/",
            $iss,
            'Only a deletion that left nothing is reported as one.',
        );
        self::assertStringContainsString(
            "ShowLeftData('{#AppName} has been removed. Its data was deleted, except what is listed here:', LeftData);",
            $iss,
            'Setup removes Tabularr and lists what is left in one message, so its message says both.',
        );
        self::assertStringContainsString(
            "ShowLeftData('{#AppName}''s data was deleted, except what is listed here:', LeftData);",
            $iss,
            'The uninstaller says that Tabularr was removed in its own closing message right after this one, so this one says only what happened to the data.',
        );
        self::assertStringContainsString('if (GetArrayLength(Result) = 0) and ((ResultCode <> 0) or DirExists(DataRootPath())) then', $iss);
    }

    /**
     * A data root holding one file of everything Tabularr stores, owned by Administrators.
     */
    private function filledRoot(string $name): string
    {
        $root = $this->folder($name) . '\\Tabularr';
        $hash = str_repeat('a1', 20);
        $runtime = [
            'admin-port.json', 'boot-banner.pid', 'boot-error.log', 'migrate.log', 'worker-bootstrap.log', 'embedded-text-extract.log',
            'notification-worker.log', 'script-task-probe.log', 'restore-report.json', \App\Backup\Recovery\BackgroundRestore::FILE_NAME, \App\Backup\Recovery\BackgroundRestore::LOCK_NAME, \App\Backup\Recovery\BackgroundRestore::CLAIM_NAME, \App\Backup\Recovery\BackgroundRestoreLauncher::LOG_FILE_NAME, 'Caddyfile', 'shutdown-intent', 'refused-start',
            'supervisor.lock', 'provision-preflight.out', 'provision-preflight.err', PortChangeNotice::FILE_NAME, 'startup-issue.txt',
            'database-recovery-form', 'database-recovery-code', 'database-recovery-attempts', 'database-recovery-account',
            PowerIntentFile::FILE_NAME, PowerIntentFile::FILE_NAME . '.tray-4120.tmp', StopRecord::FILE_NAME, MigrationLock::FILE_NAME,
            MigrationState::FILE_NAME, MigrationRunnerStartClaim::FILE_NAME, DatabaseDamageMarker::FILE_NAME, DatabaseEpoch::FILE_NAME,
            DatabaseOpenedRecord::FILE_NAME, DatabaseRecoveryLock::FILE_NAME, NewDatabaseConsent::FILE_NAME, DirectorySizeReport::FILE_NAME,
            AppProcessTableCache::FILE_NAME, \App\Core\Process\SharedToolIdentityCheck::FILE_NAME, \App\Core\Process\SharedToolIdentityCheck::FILE_NAME . '.4120.0a1b2c3d.tmp', WebTierActivityStamp::FILE_NAME, \App\Core\Diagnostics\RunnerReleaseRequest::FILE_NAME, \App\Core\Background\RunnerStartupWait::FILE_NAME, \App\Tasks\Execution\BackgroundTaskTurns::FILE_NAME, KnownBrowser::KEY_FILE, LoginFormToken::KEY_FILE, ApiTokenFingerprint::KEY_FILE,
            AddressCheckCode::KEY_FILE, \App\Web\Security\DownloadTicket::KEY_FILE, \App\Web\Setup\UnconfirmedWebhookSaves::FILE_NAME, PresetSourceSeal::KEY_FILE, OnlinePresetTurn::FILE_NAME, LoopbackRelaySighting::FILE_NAME, PlainHttpVisitorSighting::FILE_NAME, RefusedHostNames::FILE_NAME,
            UntrustedProxySighting::FILE_NAME, ChangedFolderScanLock::FILE_NAME, WebhookPortMoveLock::FILE_NAME, CliViewerTurn::FILE_NAME, NotificationSenderLock::FILE_NAME,
            MediaLocationMoveJournal::FILE_NAME, ScriptTaskProbeRun::LOCK_FILE, ScriptTaskProbeRun::REQUEST_FILE, \App\Core\Net\ThisMachineNamesFile::FILE_NAME,
            'detached-spawn-0123456789abcdef.ps1', 'background\\background-runner.log', 'task-worker\\worker-12.log',
            \App\MediaProcessing\Subtitles\Waveform\WaveformReadLauncher::LOG_FILE, \App\MediaProcessing\Subtitles\Waveform\WaveformReadLock::FOLDER . '\\9-1.lock',
            \App\MediaProcessing\Subtitles\Waveform\WaveformReadRequests::FOLDER . '\\.lock', \App\MediaProcessing\Subtitles\Waveform\WaveformReadRequests::FOLDER . '\\9.json',
            'live\\job-12.log', 'live\\job-12.log.1', 'live\\job-12.watch', 'live\\job-12.children.log', 'launch-latches\\' . $hash,
            'pacing\\' . $hash . '.lock', SilentShares::DIRECTORY . '\\' . $hash . '.json', 'php\\php.ini', 'sessions\\sess_0bd38c9486e76d29b9e3eefa076dc35c',
            'php\\' . \App\Core\Http\SystemCertificateStore::TRUSTED_ROOTS_FILE, 'php\\' . \App\Core\Http\SystemCertificateStore::TRUSTED_ROOTS_FILE . '.0a1b2c3d.tmp',
            'startup\\startup-issue.txt', 'startup\\served', 'startup\\served.4120.tmp',
            'subtitle-received\\' . str_repeat('ab', 16) . '\\' . str_repeat('cd', 16) . '.json',
            'subtitle-received\\' . str_repeat('ab', 16) . '\\.tmp\\upload-' . str_repeat('cd', 16) . '-0000.upload',
            EmbeddedTextStore::DIRECTORY_NAME . '\\12-345-678\\manifest.json', EmbeddedTextStore::DIRECTORY_NAME . '\\12-345-678\\.lock',
            EmbeddedTextStore::DIRECTORY_NAME . '\\12-345-678\\2.srt', 'updates\\Tabularr-0.1.1.4-beta-setup.exe', 'updates\\setup.log',
            'updates\\setup-outcome-0.1.0.4-beta.txt', 'caddy\\mercure.db', 'caddy\\autosave.json', 'caddy\\instance.uuid',
            'caddy\\last_clean.json', 'caddy\\locks\\storage_clean.lock', 'hls\\12-abc\\seg_00001.ts', 'hls\\12-abc\\' . HlsOutputDuty::LIMIT_FILE,
            basename(AppDataRoot::mercureHistoryPath()), MercureHistoryReset::EARLIER_NOTE_NAME,
            BackupRunLock::FILE_NAME, RestoreLock::FILE_NAME, PosterFetchLane::FILE_NAME, LibraryDrawTurn::FILE_NAME,
            \App\Library\Libraries\LibraryEditLock::FILE_NAME,
            'title-sorts\\' . md5('sort') . '.values', 'title-sorts\\' . md5('ticket') . '.ended', 'title-sorts\\lane.lock',
            'media-server-owed\\4120-0123456789abcdef.ledger', 'nfo-reads-owed\\4120-0123456789abcdef.ledger',
            'watch-history-owed\\4120-0123456789abcdef.ledger', \App\Library\Artwork\PosterSavesOwed::FOLDER . '\\4120-0123456789abcdef.ledger',
            'series-writers\\4120-0123456789abcdef.claim',
            'series-writers\\4120-0123456789abcdef.claim.lock', 'series-writers\\claims.lock',
            \App\Web\Security\DownloadTicket::USED_DIRECTORY . '\\1796275918.' . str_repeat('ab', 16),
            AddressCheckCode::RECEIPT_DIR . '\\1796275918.' . str_repeat('cd', 16),
            EmbeddedTextStore::DIRECTORY_NAME . '\\12-345-678\\t2.ass', EmbeddedTextStore::DIRECTORY_NAME . '\\12-345-678\\t2.ass.styling',
            \App\Web\PlexProvider\PlexProviderHostAddresses::FILE_NAME, \App\MetadataProvider\MetadataProviderRateLimiters::TURN_FOLDER . '\\themoviedb.turn',
        ];
        $databases = [];
        foreach ([MainDatabase::DEFAULT_FILE_NAME, RuntimeDatabase::DB_FILE_NAME] as $database) {
            array_push($databases, $database, $database . '-wal', $database . '-shm', $database . '.lock');
        }
        foreach ([
            SqliteFileSwap::APPLY_LOCK_SUFFIX, SqliteFileSwap::JOURNAL_SUFFIX, SqliteFileSwap::LANDED_LOCK_SUFFIX, SqliteFileSwap::STAGING_LOCK_SUFFIX, SqliteFileSwap::PENDING_SUFFIX,
            SqliteFileSwap::PENDING_REPORT_SUFFIX, SqliteFileSwap::APPLICABLE_REPORT_SUFFIX,
            SqliteFileSwap::SET_ASIDE_INFIX . '20261123-101112-2-wal', '.swap-0123456789ab', SqliteFileSwap::STAGING_INFIX . '0123456789ab' . SqliteFileSwap::STAGING_SUFFIX,
        ] as $suffix) {
            $databases[] = MainDatabase::DEFAULT_FILE_NAME . $suffix;
        }
        foreach ([
            'config.json', 'config.json.lock', 'config.restored-from-backup.json', 'claim-code.txt', '.write-probe-4120-0123456789ab',
            \App\Config\Writing\LibrariesAndConnectionsCopy::FILE_NAME, \App\Config\Writing\LibrariesAndConnectionsCopy::FILE_NAME . '.lock',
            \App\Config\Writing\LibrariesAndConnectionsCopy::FILE_NAME . '.4120.tmp', \App\Library\Services\LibrariesAndConnectionsStart::KEPT_ASIDE_FILE,
            'backups\\backup_v0.1.0.1234-beta_20261123_101112.db.gz',
            'library-lists\\library-list-20261123-101112\\export.json', 'library-lists\\library-list-20261123-101112\\tabularr-titles-2026-11-23.csv',
            'library-lists\\library-list-20261123-101112\\tabularr-files-2026-11-23.csv.gz', 'library-lists\\library-list-20261123-101112\\radarr-list.json',
            'watch-history\\watch-history-20261124-101112-2\\manifest.json', 'watch-history\\watch-history-20261124-101112-2\\marks.jsonl.gz',
            'watch-history\\watch-history-20261124-101112-2\\preview.json', 'watch-history\\written-0123456789abcdef.jsonl',
            'exports\\media-table-12.csv', 'cache\\artwork\\v3_12_poster.cache', 'cache\\artwork\\person_12.miss', 'cache\\icons\\plex.cache', 'cache\\online-presets.json',
            'cache\\icons\\host_cdn.example.net.probe', 'cache\\icons\\host_cdn.example.net.probing', 'cache\\icons\\host_cdn.example.net.up',
            'cache\\icons\\undelivered.marker',
            'temp\\4120\\command-0123456789abcdef.out', 'temp\\4120\\mediainfo-read-1.json', 'temp\\mediainfo-workers-6a1b2c.123\\worker_1_input.json',
            'temp\\scan-enrich-lanes-4711.6a1b2c.123\\lane_plex_scope.json', 'temp\\.Show - S01E01_track2_[eng].srt',
            'transcode\\hls\\12-abc\\playlist.m3u8', 'transcode\\hls\\12-abc\\seg_00001.ts', 'transcode\\hls\\12-abc\\.hls.lock',
            'support\\support-export_v0.1.0.1234-beta_20261123_101112.db.gz', 'support\\support-logs_v0.1.0.1234-beta_20261123_101112.log.gz',
            'tools\\ffmpeg\\.installed.json', 'tools\\ffmpeg\\bin\\ffmpeg.exe', 'tools\\mkvtoolnix\\.installed.json', 'tools\\.staging\\ffmpeg-12ab\\ffmpeg.zip',
            'tools\\.downloads\\.lock', 'tools\\.downloads\\ffmpeg-' . str_repeat('a1', 32) . '.part', 'tools\\.downloads\\speech_language_model-' . str_repeat('b2', 32) . '.tar.bz2',
            'logs\\tabularr.out.log', 'logs\\tabularr.1.out.log', 'logs\\tabularr.wrapper.log', 'logs\\tabularr.server.err.log.1',
            ...array_map(static fn(string $file): string => 'databases\\' . $file, $databases),
            ...array_map(static fn(string $file): string => 'runtime\\' . $file, $runtime),
        ] as $file) {
            $this->file($root . '\\' . $file, "tabularr\n");
        }
        $this->file($root . '\\config.json', "{}\n");
        $this->file($root . '\\' . \App\Config\Writing\LibrariesAndConnectionsCopy::FILE_NAME, "{\"format\": 1, \"connections\": {}, \"libraries\": []}\n");
        $this->file($root . '\\logs\\app.log', self::LOG_LINE);
        $this->file($root . '\\logs\\app.log.20261123-101112.gz', (string) gzencode(self::LOG_LINE));
        $this->file($root . '\\logs\\check-for-updates.log.20261123-101112', self::LOG_LINE);
        $this->file($root . '\\logs\\fix-subtitle-files.log', "[DEBUG] 2026-11-23 10:00:00.000 +00:00: [FixSubtitleFiles] started\n");
        $this->file($root . '\\logs\\database_errors.log', '');
        $this->file($root . '\\logs\\install.log', "**********************\nHost Application: powershell.exe -File post-install.ps1\n");
        foreach ([...AppDataRoot::HAND_FILLED_FOLDERS] as $folder) {
            mkdir($root . '\\' . $folder);
        }
        $this->ps("& icacls.exe '{$root}' /setowner '*S-1-5-32-544' /T /L /C /Q | Out-Null; 'ok'");

        return $root;
    }

    private function file(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /** @return array{int, string} the exit code and what it left, a path a line */
    private function delete(string $root): array
    {
        $report = $this->createTemporaryDirectory('data-deletion-report') . '\\report.txt';
        [$code, $errors] = $this->runPowerShellScript(self::DELETE_SCRIPT, ['-DataDir', $root, '-Report', $report]);

        return [$code, $this->whatItLeft($report, $code, $errors)];
    }

    /**
     * The same in a process of its own, as Setup and the uninstaller start it.
     *
     * @return array{int, string}
     */
    private function deleteInItsOwnProcess(string $root): array
    {
        $report = $this->createTemporaryDirectory('data-deletion-report') . '\\report.txt';
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT, '-DataDir', $root, '-Report', $report,
        ]);
        $process->setTimeout(null);
        $process->run();
        $code = (int) $process->getExitCode();

        return [$code, $this->whatItLeft($report, $code, $process->getErrorOutput())];
    }

    /** With nothing left there is no report, because Setup reads an empty one as one empty line. */
    private function whatItLeft(string $report, int $code, string $errors): string
    {
        $text = is_file($report) ? (string) file_get_contents($report) : $errors . ($code === 0 ? '' : 'no report');
        self::assertSame($code !== 0, is_file($report), $text);

        return trim(str_replace(["\xEF\xBB\xBF", "\r"], '', $text));
    }
}
