<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Config\AppDataRoot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Deployment\FillsDataRoots;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The command a Linux package names after its removal deletes what Tabularr stored in the data root
 * and nothing a person put there, follows no link, and names what it left.
 *
 * It runs `deploy/delete-data-root.sh` with bash on data roots it makes, which hold a file or a
 * folder of every name in the list of the data root's names, AppDataRoot::NAMES, as
 * `WindowsDataDeletionTest` does for the Windows script.
 */
final class LinuxDataDeletionTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use FillsDataRoots;

    private const string DELETE_SCRIPT = 'deploy/delete-data-root.sh';

    /** A log line as the app writes one, which makes a log Tabularr's. */
    private const string LOG_LINE = "[INFO] 2026-11-23 10:00:00.000 -08:00 [boot] started\n";

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** Everything Tabularr stores goes, backups included, with the data root, and nothing is named. */
    public function testADataRootOfTabularrsOwnFilesIsDeletedWhole(): void
    {
        $root = $this->filledRoot('whole');
        self::assertNotSame([], glob($root . '/backups/*') ?: []);

        [$code, $said, $left] = $this->delete($root);

        self::assertSame([0, "Tabularr's data in {$root} was deleted.", []], [$code, $said, $left]);
        self::assertDirectoryDoesNotExist($root);
    }

    /**
     * Caddy's own state goes too. On Linux the data root is the tabularr account's home, so the Caddy
     * inside the server keeps its settings in `.config/caddy` and its data in `.local/share/caddy`
     * there, as a Debian guest's install showed, and a file a person put in `.config` stays.
     */
    public function testCaddysStateInTheAccountsHomeIsDeleted(): void
    {
        $root = $this->filledRoot('caddy');
        $this->file($root . '/.config/caddy/autosave.json', '{}');
        $this->file($root . '/.local/share/caddy/instance.uuid', 'x');
        $this->file($root . '/.local/share/caddy/last_clean.json', '{}');

        self::assertSame([0, "Tabularr's data in {$root} was deleted.", []], $this->delete($root));

        $mine = $this->filledRoot('caddy-mine');
        $this->file($mine . '/.config/caddy/autosave.json', '{}');
        $this->file($mine . '/.config/my-editor/settings.ini', "mine\n");

        [$code, , $left] = $this->delete($mine);

        self::assertSame([3, [$mine . '/.config/my-editor']], [$code, $left]);
        self::assertFileDoesNotExist($mine . '/.config/caddy/autosave.json');
    }

    /**
     * The names of Caddy's folders and of the mark of an upload's folder reach only what Caddy and
     * Tabularr write there: another program's folder in `.config` or `.local/share`, a file of a person's
     * own in Caddy's folder, and a file beside an upload stay, and an `.ignore` file outside an upload's
     * folder is not Tabularr's.
     */
    public function testTheAccountsHomeFoldersAndAnUploadsMarkReachOnlyTheirOwnNames(): void
    {
        $root = $this->filledRoot('home-names');
        $upload = 'runtime/subtitle-received/0123456789abcdef0123456789abcdef/.tmp';
        $mine = ['.config/my-editor/settings.ini', '.config/caddy/my-site.caddy', '.local/share/other-app/data.db', '.local/notes.txt', $upload . '/my-subtitle.srt', 'temp/.ignore', 'backups/.ignore'];
        foreach ($mine as $file) {
            $this->file($root . '/' . $file, "mine\n");
        }
        $this->file($root . '/' . $upload . '/.ignore', '');

        [$code, , $left] = $this->delete($root);

        $expected = array_map(static fn(string $file): string => $root . '/' . $file, ['.config/caddy/my-site.caddy', '.config/my-editor', '.local/notes.txt', '.local/share/other-app', $upload . '/my-subtitle.srt', 'backups/.ignore', 'temp/.ignore']);
        sort($expected);
        self::assertSame([3, $expected], [$code, $left]);
        self::assertFileDoesNotExist($root . '/' . $upload . '/.ignore');
        self::assertFileDoesNotExist($root . '/.config/caddy/autosave.json');
    }

    /**
     * A file a person put in the data root stays with the folders above it and is named, in the data
     * root itself, beside the backups, among the logs, in the folders a person fills by hand, and in
     * a tool folder Tabularr did not install, while everything of Tabularr's beside them goes.
     */
    public function testWhatAPersonPutThereStaysAndIsNamed(): void
    {
        $root = $this->filledRoot('mine');
        $mine = ['My Notes.txt', 'backups/my-own-backup.txt', 'databases/other.db', 'logs/vendor.log', 'tasks/MyTask.php', 'scripts/notify.sh', 'cache/artwork/holiday.jpg'];
        foreach ($mine as $file) {
            $this->file($root . '/' . $file, "mine\n");
        }
        $this->file($root . '/tools/mine/notes.txt', "mine\n");
        $this->file($root . '/Personal/2026/letter.txt', "mine\n");

        [$code, $said, $left] = $this->delete($root);

        self::assertSame(3, $code);
        self::assertSame("Tabularr's data in {$root} was deleted, except what is listed here, which Tabularr did not make or could not delete:", $said);
        $expected = [...array_map(static fn(string $file): string => $root . '/' . $file, $mine), $root . '/tools/mine', $root . '/Personal'];
        sort($expected);
        self::assertSame($expected, $left);
        foreach ($mine as $file) {
            self::assertFileExists($root . '/' . $file);
        }
        self::assertFileExists($root . '/Personal/2026/letter.txt');
        self::assertFileDoesNotExist($root . '/config.json');
        self::assertFileDoesNotExist($root . '/databases/tabularr.db');
        self::assertFileDoesNotExist($root . '/logs/app.log');
        self::assertSame(['my-own-backup.txt'], array_map('basename', glob($root . '/backups/*') ?: []));
        self::assertDirectoryDoesNotExist($root . '/runtime');
    }

    /** A folder that keeps many files of somebody else's is named once. */
    public function testManyFilesLeftInOneFolderAreNamedByTheFolder(): void
    {
        $root = $this->filledRoot('many');
        for ($i = 1; $i <= 6; $i++) {
            $this->file($root . '/databases/other-' . $i . '.db', "mine\n");
        }

        [$code, , $left] = $this->delete($root);

        self::assertSame([3, [$root . '/databases (6 files and folders Tabularr did not make)']], [$code, $left]);
    }

    /** A link in the data root stays, and so does what it leads to, also where its name is Tabularr's. */
    public function testALinkIsNotFollowed(): void
    {
        $root = $this->filledRoot('link');
        $elsewhere = $this->createTemporaryDirectory('linked-databases');
        $this->file($elsewhere . '/tabularr.db', 'x');
        $this->removeTree($root . '/databases');
        if (!@symlink($elsewhere, $root . '/databases')) {
            self::markTestSkipped('This account cannot make a symbolic link here.');
        }

        [$code, , $left] = $this->delete($root);

        self::assertSame([3, [$root . '/databases (a link, which was not followed)']], [$code, $left]);
        self::assertFileExists($elsewhere . '/tabularr.db');
    }

    /**
     * A file name with a new line or an escape character is named on one line, with each control
     * character shown as a question mark, so a name cannot add a line of its own to the list or
     * change the terminal the command runs in.
     */
    public function testAControlCharacterInAFileNameIsShownAsAQuestionMark(): void
    {
        $root = $this->filledRoot('control');
        $made = new Process([(string) self::bash(), '-c', 'touch -- "$1/My notes"$\'\\n\'"Tabularr\'s data was deleted.txt" "$1/backups/red"$\'\\e\'"[31m.txt"', 'bash', $root]);
        $made->run();
        self::assertTrue($made->isSuccessful(), $made->getErrorOutput());

        [$code, , $left] = $this->delete($root);

        self::assertSame([3, [$root . '/My notes?Tabularr\'s data was deleted.txt', $root . '/backups/red?[31m.txt']], [$code, $left]);
    }

    /**
     * A socket of Tabularr's goes with its other files, such as the admin socket of the Caddy inside
     * the server, which stays in the runtime folder when the server was stopped by force, while a
     * socket of another name stays.
     */
    public function testASocketOfTabularrsIsDeleted(): void
    {
        if (!in_array('unix', stream_get_transports(), true)) {
            self::markTestSkipped('PHP cannot make a socket file on this host.');
        }
        $root = $this->filledRoot('socket');
        $sockets = [];
        foreach (['runtime/' . AppDataRoot::ADMIN_SOCKET, 'runtime/my-own.sock'] as $name) {
            // The filled root holds a plain file of the name, and a socket is not made over one.
            if (is_file($root . '/' . $name)) {
                unlink($root . '/' . $name);
            }
            $socket = stream_socket_server('unix://' . $root . '/' . $name, $errorCode, $error);
            self::assertNotFalse($socket, $error ?? 'PHP gave no reason.');
            $sockets[] = $socket;
        }
        array_map(fclose(...), $sockets);
        clearstatcache();
        self::assertSame('socket', filetype($root . '/runtime/' . AppDataRoot::ADMIN_SOCKET));

        [$code, , $left] = $this->delete($root);

        self::assertSame([3, [$root . '/runtime/my-own.sock']], [$code, $left]);
    }

    /**
     * The folders config.json has Tabularr keep its data in outside the data root are named after
     * what was left, as the Windows uninstaller names them, and nothing in them is deleted. A setting
     * inside the data root, one that is not a whole path, one naming a folder that does not exist, a
     * second setting naming the same folder, and a key of the same name in another object name nothing.
     */
    public function testTheFoldersTheSettingsPlaceOutsideTheDataRootAreNamedAndKept(): void
    {
        $databases = str_replace('\\', '/', $this->createTemporaryDirectory('elsewhere-databases'));
        $trash = str_replace('\\', '/', $this->createTemporaryDirectory("elsewhere trash 'kept'"));
        $this->file($databases . '/tabularr.db', 'x');
        $this->file($trash . '/Movie (2021).mkv', 'x');
        mkdir($trash . '/library');
        $root = $this->filledRoot('elsewhere');
        $settings = [
            'db_dir' => $this->posix($databases) . '/',
            'trash_dir' => $this->posix($trash),
            'db_backup_dir' => $this->posix($databases),
            'temp_dir' => $this->posix($root) . '/temp',
            'log_dir' => 'logs-somewhere',
            'transcode_dir' => $this->posix($databases) . '/never-made',
        ];
        // Written with its slashes escaped, as another program may write it, which reads the same.
        $config = (string) json_encode(['schema_version' => 4, 'global_config' => $settings, 'libraries' => [['trash_dir' => $this->posix($trash) . '/library']]], JSON_PRETTY_PRINT);
        file_put_contents($root . '/config.json', $config);

        [$code, $said] = $this->runScript($this->posix($root));

        $posixRoot = $this->posix($root);
        self::assertSame(3, $code);
        self::assertSame(
            "Tabularr's data in {$posixRoot} was deleted.\n"
            . "These folders outside {$posixRoot}, where the settings had Tabularr keep its data, were not deleted:\n"
            . '    ' . $this->posix($databases) . "\n    " . $this->posix($trash) . "\n",
            $said,
        );
        self::assertFileExists($databases . '/tabularr.db');
        self::assertFileExists($trash . '/Movie (2021).mkv');
        self::assertDirectoryDoesNotExist($root);
    }

    /**
     * The script runs with the bash 3.2 that macOS ships, so it uses nothing a later bash added, and
     * expands an array that may be empty only through a check that it is set, because before 4.4
     * bash calls an empty array unbound under `set -u`. A Debian guest ran it under a bash 3.2 built
     * from GNU's source.
     */
    public function testTheScriptUsesNothingTheBashOfAMacLacks(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT);
        $code = (string) preg_replace('/^\s*#.*$/m', '', $script);
        $later = [
            'an associative array' => '/\b(?:declare|local|typeset)\s+-[a-zA-Z]*A/',
            'mapfile or readarray' => '/\b(?:mapfile|readarray)\b/',
            'a change of case' => '/\$\{[A-Za-z_][A-Za-z0-9_]*(?:\[[^]]*\])?(?:,,?|\^\^?)\}/',
            'a pipe of both outputs' => '/\|&/',
            'an append of both outputs' => '/&>>/',
            'a case that falls through' => '/;;&|;&/',
            'a coprocess' => '/\bcoproc\b/',
            'a transformation' => '/\$\{[^}]*@[QEPAKaUuL]\}/',
            'a negative index' => '/\[\s*-[0-9]+\s*\]\}/',
        ];
        foreach ($later as $what => $pattern) {
            self::assertDoesNotMatchRegularExpression($pattern, $code, "The script uses {$what}, which the bash of a Mac does not have.");
        }
        preg_match_all('/(.{0,40})"\$\{([A-Za-z_][A-Za-z0-9_]*)\[@\]\}"/', $code, $uses, PREG_SET_ORDER);
        self::assertNotSame([], $uses);
        foreach ($uses as [, $before, $array]) {
            if (in_array($array, ['LOG_NAMES', 'KIND_DIRS'], true)) {
                continue;
            }
            self::assertStringEndsWith('${' . $array . '[@]+', $before, "{$array} may be empty, so it is expanded only when it is set.");
        }
    }

    /**
     * Root never deletes below the data root: it starts the script again as the tabularr account, or,
     * when that account is gone, as the user and group that own the data root by their numbers, and it
     * deletes as root itself only in a data root root owns. The script starts itself again by its whole
     * path, because it changes to the folder / first, so a run started by a relative path is the same.
     * A Debian guest ran each case as root, which this test cannot.
     */
    public function testRootStartsTheDeletionAsTheOwnerOfTheDataRootByTheScriptsWholePath(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT);
        self::assertStringContainsString('SCRIPT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)/${BASH_SOURCE[0]##*/}', $script);
        preg_match_all('/^.*--as-account "\$DATA_ROOT".*$/m', $script, $starts);
        self::assertCount(3, $starts[0]);
        self::assertStringContainsString('runuser -u "$ACCOUNT" -- bash "$SCRIPT" --as-account', $starts[0][0]);
        self::assertStringContainsString('sudo -u "#$OWNER_UID" -- bash "$SCRIPT" --as-account', $starts[0][1]);
        self::assertStringContainsString('chroot --userspec="+$OWNER_UID:+$OWNER_GID" --groups="+$OWNER_GID" --skip-chdir / bash "$SCRIPT" --as-account', $starts[0][2]);
        $root = substr($script, (int) strpos($script, 'if [[ $(id -u) == 0 ]]; then'));
        $root = substr($root, 0, (int) strpos($root, "\nelif [[ -O \$DATA_ROOT ]]"));
        self::assertSame(1, substr_count($root, 'lines=$(delete_contents)'));
        self::assertMatchesRegularExpression('/elif \[\[ \$OWNER_UID != 0 \]\]; then.*?\n    else\n        lines=\$\(delete_contents\)\n    fi/s', $root);
        self::assertStringNotContainsString('"${BASH_SOURCE[0]}" --as-account', $script);
    }

    /**
     * The copy the packages leave in /var/lib/tabularr-removed stays while the data root is there, so
     * the command the removal printed runs again, as after a person moved their own files out of the
     * data root, and it goes, with its folder, once the data root is gone, which a run that finds the
     * data root gone already does too. Only root runs the copy, so a Debian guest ran both runs, which
     * this test cannot, and this test reads where the script deletes it.
     */
    public function testTheCopyThePackagesLeaveStaysUntilTheDataRootIsGone(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT);
        preg_match('/^remove_copy\(\) \{\n(.*?)\n\}$/ms', $script, $function);
        self::assertSame(
            '    if [[ $(id -u) == 0 && $SCRIPT == "$REMOVED_COPY" && ! -e $DATA_ROOT && ! -L $DATA_ROOT ]]; then' . "\n"
            . '        rm -f -- "$REMOVED_COPY"' . "\n"
            . '        rmdir -- "${REMOVED_COPY%/*}" 2>/dev/null' . "\n"
            . '    fi',
            $function[1] ?? null,
        );
        self::assertSame(1, substr_count($script, 'rm -f -- "$REMOVED_COPY"'), 'Only remove_copy deletes the copy.');
        self::assertStringContainsString("    echo \"\$DATA_ROOT does not exist, so there is nothing to delete.\"\n    remove_copy\n    exit 0", $script);
        self::assertMatchesRegularExpression('/\nremove_copy\n\nif \[\[ -z \$left_text \]\]; then\n    echo "Tabularr\'s data in/', $script);
    }

    public function testADataRootThatDoesNotExistIsNothingLeft(): void
    {
        $root = $this->createTemporaryDirectory('none') . '/tabularr';

        self::assertSame([0, "{$root} does not exist, so there is nothing to delete.", []], $this->delete($root));
    }

    /**
     * A data root holding a file or a folder of every name in the list of the data root's names, and
     * a log of each kind the app writes.
     */
    private function filledRoot(string $name): string
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory('linux-data-' . $name)) . '/tabularr';
        $this->fillKind($root, 'root', []);
        $this->file($root . '/' . AppDataRoot::name(AppDataRoot::WRITE_PROBE, '4120-0123456789ab'), '');
        $this->file($root . '/config.json', "{}\n");
        $this->file($root . '/logs/app.log', self::LOG_LINE);
        $this->file($root . '/logs/app.log.20261123-101112.gz', (string) gzencode(self::LOG_LINE));
        $this->file($root . '/logs/check-for-updates.log.20261123-101112', self::LOG_LINE);
        $this->file($root . '/logs/database_errors.log', '');
        foreach (AppDataRoot::RETIRED_LOGS as $log) {
            $this->file($root . '/logs/' . $log, self::LOG_LINE);
        }
        // A backup of each kind the app makes, which goes with the rest.
        $this->file($root . '/backups/backup_v0.2.0.26503-beta_20261221_101112.db', 'x');
        $this->file($root . '/backups/pre_update_v0.2.0.26503-beta_from_v358_20261221_101112.db.gz', 'x');

        return $root;
    }

    /**
     * Runs the script on a data root.
     *
     * @return array{int, string, list<string>} the exit code, its first line, and the paths it left, sorted
     */
    private function delete(string $root): array
    {
        [$code, $output] = $this->runScript($root);
        $lines = explode("\n", rtrim($output));
        $said = (string) array_shift($lines);
        $left = array_map(static fn(string $line): string => substr($line, 4), $lines);
        sort($left);

        return [$code, $said, $left];
    }

    /**
     * Runs the script on a data root.
     *
     * @return array{int, string} the exit code and what it printed
     */
    private function runScript(string $root): array
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the script with.');
        }
        $process = new Process([$bash, dirname(__DIR__, 3) . '/' . self::DELETE_SCRIPT, $root]);
        $process->setTimeout(120);
        $process->run();
        self::assertSame('', $process->getErrorOutput());

        return [(int) $process->getExitCode(), str_replace("\r", '', $process->getOutput())];
    }

    /**
     * A path as a whole path the script reads, which on Windows is the drive's folder in Git Bash, such
     * as /c/Users for C:/Users, because the script takes a setting for a folder only when it starts with
     * a slash.
     */
    private function posix(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' && preg_match('~^([A-Za-z]):/~', $path, $drive) === 1
            ? '/' . strtolower($drive[1]) . substr($path, 2)
            : $path;
    }

    private function removeTree(string $path): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }

    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return is_executable('/bin/bash') ? '/bin/bash' : null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return $git->isSuccessful() && is_file($candidate) ? $candidate : null;
    }
}
