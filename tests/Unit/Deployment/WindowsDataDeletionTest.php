<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Backup\BackupWorkingFolder;
use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\AppDataRoot;
use App\Core\Files\TempDirectoryNames;
use App\Core\Process\NonInheritingSpawn;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\Streaming\HlsSessionManager;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\ToolPackage;
use App\Web\PresetBrowser\LibraryDrawTurn;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Deployment\LocksDataRoots;

/**
 * Deleting all data on Windows deletes what Tabularr stored, also where a link of the data root
 * or of one of its own folders leads, follows no other link, and names what it left.
 *
 * It runs `deploy/windows/installer/delete-data-root.ps1`, which Setup and the uninstaller run,
 * on data roots it makes, which hold a file or a folder of every name in the list of the data root's
 * names, AppDataRoot::NAMES.
 */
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
     * The names the writers themselves make go, with the data root: the backups from before an
     * update and the working folder beside the database, a process's scratch folder and a scan's
     * folder in the temp folder with names after a person's files, a stream's own files, the turn
     * of a library drawing, a live log's mark, the last watch history save, the output a Windows
     * spawn writes beside a log, the embedded subtitle text queue, and the Mac app's update.
     */
    public function testWhatTheWritersNameIsDeleted(): void
    {
        $root = $this->folder('writers') . '\\Tabularr';
        $this->file($root . '\\config.json', '{}');
        $this->file($root . '\\databases\\tabularr.db', 'x');
        $stem = PreUpdateBackupName::stem('v0.2.0.26473-beta', 358, 1_766_300_000);
        foreach (['.db', '.db.gz', '.db.gz.0a1b2c3d.tmp', PreUpdateBackupName::SETTINGS_SUFFIX] as $ending) {
            $this->file($root . '\\backups\\' . $stem . $ending, 'x');
        }
        $working = str_replace('/', '\\', BackupWorkingFolder::besideDatabase($root . '\\databases\\tabularr.db'));
        $this->file($working . '\\' . $stem . '.db', 'x');
        $this->file($working . '\\0a1b2c3d4e5f\\' . $stem . '_2.db-journal', 'x');
        $scratch = $root . '\\temp\\' . TempDirectoryNames::scratchDirectoryName('4120');
        foreach (['statistics-writer-1.json', 'Holiday (2026).en.srt', '.Holiday (2026)_track3_[eng].srt', 'track-text-0123456789abcdef\\cues.txt', 'ocr-0123456789ab\\000.pgm'] as $name) {
            $this->file($scratch . '\\' . $name, 'x');
        }
        $this->file($root . '\\temp\\' . TempDirectoryNames::LANES_PREFIX . '4120.65f0a1b2c3d4e.12345678\\lane_mediainfo_stderr.txt', 'x');
        foreach (['runtime\\hls', 'transcode\\hls'] as $streams) {
            foreach ([HlsSessionManager::DURATION_FILE, HlsSessionManager::ALIVE_FILE, HlsSessionManager::SERVED_PLAYLIST_FILE, HlsSessionManager::SOURCE_FILE, HlsSessionManager::SOURCE_PATH_FILE, HlsSessionManager::SOURCE_STAMP_FILE] as $name) {
                $this->file($root . '\\' . $streams . '\\296296_0_mxals071qkhf4u-1_snone_bfull\\' . $name, 'x');
            }
        }
        $this->file($root . '\\runtime\\' . LibraryDrawTurn::HOLDER_FILE_NAME, 'x');
        $this->file($root . '\\runtime\\' . LibraryDrawTurn::DROPPED_FILE_NAME, 'x');
        $this->file($root . '\\runtime\\live\\job-7.active', 'x');
        $this->file($root . '\\watch-history\\' . WatchHistoryStore::LAST_NAME, 'x');
        $this->file(NonInheritingSpawn::outputFileFor($root . '\\runtime\\task-worker\\worker-7.log'), 'x');
        $this->file(NonInheritingSpawn::outputFileFor($root . '\\runtime\\' . AppDataRoot::MIGRATE_LOG), 'x');
        $this->file($root . '\\runtime\\embedded-text\\' . AppDataRoot::EMBEDDED_TEXT_QUEUE_LOCK, 'x');
        $this->file($root . '\\runtime\\embedded-text\\' . AppDataRoot::name(AppDataRoot::EMBEDDED_TEXT_WORKER_RESERVED, 2), 'x');
        $this->file($root . '\\runtime\\updates\\' . AppDataRoot::UPDATE_DOWNLOAD_PREFIX . '0.2.0.26473-beta.dmg.part', 'x');
        $this->file($root . '\\runtime\\updates\\' . AppDataRoot::UPDATE_MAC_APP_LOG, 'x');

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
        // A folder Tabularr unpacked no tool into, one of the user's own, and a title folder in the
        // temp folder, whose name of digits alone is no process's scratch folder.
        $this->file($root . '\\tools\\mkvtoolnix\\mkvmerge.exe', "mine\n");
        $this->file($root . '\\holiday\\2026\\beach.mkv', "mine\n");
        $this->file($root . '\\temp\\1917\\letter.txt', "mine\n");

        [$code, $left] = $this->deleteInItsOwnProcess($root);

        self::assertSame(3, $code);
        $expected = [...array_map(static fn(string $file): string => $root . '\\' . $file, $foreign), $root . '\\tools\\mkvtoolnix', $root . '\\holiday', $root . '\\temp\\1917'];
        sort($expected);
        $lines = explode("\n", $left);
        sort($lines);
        self::assertSame($expected, $lines);
        foreach ($foreign as $file) {
            self::assertFileExists($root . '\\' . $file);
        }
        self::assertFileExists($root . '\\holiday\\2026\\beach.mkv');
        self::assertFileExists($root . '\\tools\\mkvtoolnix\\mkvmerge.exe');
        self::assertFileExists($root . '\\temp\\1917\\letter.txt');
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
        $planted = [$root . '\\backups', $root . '\\stuff', $root . '\\temp\\scratch-4120\\deep', $root . '\\tools\\ffmpeg\\deep', $root . '\\runtime\\php\\opcache', $root . '\\scripts\\shared'];
        foreach (glob($root . '\\backups\\*') ?: [] as $backup) {
            unlink($backup);
        }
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
        foreach (['logs\\app.log', 'databases\\tabularr.db', 'databases\\runtime.db'] as $gone) {
            self::assertFileDoesNotExist($drive . '\\' . $gone);
        }
        self::assertSame([], glob($drive . '\\backups\\backup_*'));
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
        $entrypoint = $this->read('deploy/docker/entrypoint.sh');
        preg_match("/^KNOWN_DATA_ROOT_CHILDREN='([^']+)'$/m", $entrypoint, $known);
        $expected = array_values(array_diff(explode(' ', $known[1] ?? ''), ['config.json', 'claim-code.txt', '.config', '.local']));
        $actual = array_keys(AppDataRoot::NAMES['root']['folders']);
        sort($expected);
        sort($actual);

        self::assertSame($expected, $actual);
        self::assertSame(['tasks', 'scripts'], AppDataRoot::HAND_FILLED_FOLDERS);
        self::assertStringContainsString("'tasks' = 'empty'; 'scripts' = 'empty'", $script, 'The user fills these by hand, so a file in one is never deleted.');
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
     * A data root holding a file or a folder of every name in the list of the data root's names,
     * AppDataRoot::NAMES, with each part a pattern may leave out both taken and left out and each
     * choice taken once, and a log of each kind the app writes, all owned by Administrators.
     */
    private function filledRoot(string $name): string
    {
        $root = $this->folder($name) . '\\Tabularr';
        $this->fillKind($root, 'root', []);
        $this->file($root . '\\' . AppDataRoot::name(AppDataRoot::WRITE_PROBE, '4120-0123456789ab'), '');
        $this->file($root . '\\config.json', "{}\n");
        $this->file($root . '\\' . AppDataRoot::LIBRARIES_AND_CONNECTIONS_FILE, "{\"format\": 1, \"connections\": {}, \"libraries\": []}\n");
        $this->file($root . '\\logs\\app.log', self::LOG_LINE);
        $this->file($root . '\\logs\\app.log.20261123-101112.gz', (string) gzencode(self::LOG_LINE));
        $this->file($root . '\\logs\\check-for-updates.log.20261123-101112', self::LOG_LINE);
        $this->file($root . '\\logs\\fix-subtitle-files.log', "[DEBUG] 2026-11-23 10:00:00.000 +00:00: [FixSubtitleFiles] started\n");
        $this->file($root . '\\logs\\database_errors.log', '');
        $this->file($root . '\\logs\\install.log', "**********************\nHost Application: powershell.exe -File post-install.ps1\n");
        foreach (AppDataRoot::RETIRED_LOGS as $log) {
            $this->file($root . '\\logs\\' . $log, self::LOG_LINE);
        }
        foreach (['tabularr.out.log', 'tabularr.1.out.log', 'tabularr.wrapper.log', 'tabularr.server.err.log.1'] as $log) {
            $this->file($root . '\\logs\\' . $log, "tabularr\n");
        }
        $this->ps("& icacls.exe '{$root}' /setowner '*S-1-5-32-544' /T /L /C /Q | Out-Null; 'ok'");

        return $root;
    }

    /**
     * Writes a file of every name a kind of folder holds and a folder of every folder it holds, and
     * fills those in turn. A kind that is already being filled further up is left empty, so a tree
     * of unpacked files ends.
     *
     * @param list<string> $above the kinds being filled further up
     */
    private function fillKind(string $folder, string $kind, array $above): void
    {
        $rule = AppDataRoot::kind($kind);
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $files = [];
        foreach ($rule['files'] as $pattern) {
            array_push($files, ...self::samples($pattern));
        }
        foreach ($rule['siblings'] as $sibling) {
            foreach (self::samples($sibling) as $ending) {
                $files[] = ($files[0] ?? '') . $ending;
            }
        }
        // A tree of unpacked files names a file and a folder by the same pattern, so the folder keeps the name.
        $folders = [];
        foreach (array_keys($rule['folders']) as $pattern) {
            array_push($folders, ...self::samples($pattern));
        }
        foreach (array_unique($files) as $file) {
            $this->file($folder . '\\' . $file . (in_array($file, $folders, true) ? '.file' : ''), "tabularr\n");
        }
        if ($rule['record'] !== '') {
            $this->file($folder . '\\' . $rule['record'], '{}');
        }
        if (in_array($kind, $above, true)) {
            return;
        }
        foreach ($rule['folders'] as $pattern => $folderKind) {
            foreach (self::samples($pattern) as $sample) {
                $this->fillKind($folder . '\\' . $sample, $folderKind, [...$above, $kind]);
            }
        }
    }

    /**
     * Names a pattern of AppDataRoot::NAMES gives: one that leaves every optional part out and takes
     * the first choice, and one for each further choice that takes every optional part.
     *
     * @return list<string>
     */
    private static function samples(string $pattern): array
    {
        // No group has more choices than the pattern has bars, so this many variants take each choice once.
        $most = substr_count($pattern, '|') + 1;
        $names = [];
        for ($variant = 0; $variant <= $most; $variant++) {
            $names[] = self::sample($pattern, $variant);
        }

        return array_values(array_unique($names));
    }

    /** The name a pattern gives in one variant, see {@see samples()}. */
    private static function sample(string $pattern, int $variant): string
    {
        $values = [
            'number' => '4120', 'number:8' => '20261123', 'number:6' => '101112', 'number:1-12' => '1796275918', 'number:1-3' => '2',
            'hex' => 'ab12', 'name' => '12-abc', 'word' => 'ffmpeg', 'word_' => 'eng', 'numbers' => '2026-11-23', 'any' => 'unpacked',
            'alnum' => 'srt', 'alnumdash' => 'themoviedb', 'alnumdots' => 'a1.b2', 'hexdots' => '6a1b2c.123', 'lower' => 'save',
            'lowerunder' => 'plex_scope', 'lowernum' => 'bin', 'lowernumdots' => 'tar.xz', 'version' => '0.1.0.1234-beta',
            'session' => '0bd38c9486e76d29b9e3eefa076dc35c',
        ];
        $name = '';
        // For each group that is open, whether its text is left out, which of its choices is read, and which one is taken.
        $skip = [];
        $choice = [];
        $take = [];
        $length = strlen($pattern);
        for ($at = 0; $at < $length; $at++) {
            $character = $pattern[$at];
            $skipping = in_array(true, $skip, true);
            if ($character === '\\') {
                $name .= $skipping ? '' : $pattern[++$at];
            } elseif ($character === '{') {
                $close = (int) strpos($pattern, '}', $at);
                $part = substr($pattern, $at + 1, $close - $at - 1);
                $at = $close;
                if (!$skipping) {
                    $name .= $values[$part] ?? (str_starts_with($part, 'hex:') ? str_repeat('a1', intdiv((int) substr($part, 4), 2)) : $part);
                }
            } elseif ($character === '[' || $character === '(') {
                $count = substr_count(self::groupAt($pattern, $at + 1), '|') + 1;
                $take[] = max(0, $variant - 1) % $count;
                $choice[] = 0;
                $skip[] = ($character === '[' && $variant === 0) || end($take) !== 0;
            } elseif ($character === ']' || $character === ')') {
                array_pop($skip);
                array_pop($choice);
                array_pop($take);
            } elseif ($character === '|' && $skip !== []) {
                $top = count($skip) - 1;
                $choice[$top]++;
                $skip[$top] = $choice[$top] !== $take[$top];
            } elseif (!$skipping) {
                $name .= $character;
            }
        }

        return $name;
    }

    /** The text of the group that holds a place in a pattern, without the groups inside it. */
    private static function groupAt(string $pattern, int $at): string
    {
        $depth = 0;
        $start = $at;
        while ($start > 0) {
            $character = $pattern[$start - 1];
            if ($character === ')' || $character === ']') {
                $depth++;
            } elseif ($character === '(' || $character === '[') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            $start--;
        }
        $text = '';
        $depth = 0;
        for ($i = $start; $i < strlen($pattern); $i++) {
            $character = $pattern[$i];
            if ($character === '(' || $character === '[') {
                $depth++;
            } elseif ($character === ')' || $character === ']') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0) {
                $text .= $character;
            }
        }

        return $text;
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
