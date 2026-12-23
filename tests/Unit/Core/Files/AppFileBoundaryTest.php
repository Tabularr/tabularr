<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Files\AppFileBoundary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;

/**
 * The files that decide what the install runs, which no file task reaches and no library or
 * import names. Each spelling below is one a request could send to get around a plain prefix
 * test.
 */
final class AppFileBoundaryTest extends TestCase
{
    use PinsATemporaryDataRoot;

    private string $root;
    private string $program;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->root = AppDataRoot::resolve();
        mkdir(AppDataRoot::tasksDir(), 0777, true);
        mkdir($this->root . '/media', 0777, true);
        $this->program = $this->root . '-program';
        mkdir($this->program . '/web', 0777, true);
        AppDataRoot::setAppRootForTests($this->program);
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        self::removeTemporaryTree($this->program);
    }

    /** @return iterable<string, array{string}> */
    public static function neverWritten(): iterable
    {
        yield 'config.json' => ['{root}/config.json'];
        yield 'a script task' => ['{root}/tasks/Evil.php'];
        yield 'the tasks folder' => ['{root}/tasks'];
        yield 'a program for a Script target' => ['{root}/scripts/evil.sh'];
        yield 'a managed tool' => ['{root}/tools/ffmpeg/ffmpeg'];
        yield 'the rendered Caddyfile' => ['{root}/runtime/Caddyfile'];
        yield 'the data root itself' => ['{root}'];
        yield 'the folder that holds the data root' => ['{root}/..'];
        yield 'a traversal into the folder' => ['{root}/media/../tasks/Evil.php'];
        yield 'another case' => ['{ROOT}/TASKS/EVIL.PHP'];
        yield 'a trailing dot Windows drops' => ['{root}/tasks./Evil.php'];
        yield 'a trailing space Windows drops' => ['{root}/config.json '];
        // On Linux and macOS a backslash is part of a name, so such a path names no file of the app.
        if (DIRECTORY_SEPARATOR === '\\') {
            yield 'backslashes' => ['{backslash}/tasks/Evil.php'];
        }
        yield 'the program folder' => ['{program}/web/index.php'];
        yield 'a filesystem root' => ['{filesystem root}'];
    }

    #[DataProvider('neverWritten')]
    public function testAWriteIsRefusedThere(string $path): void
    {
        self::assertNotNull(AppFileBoundary::writeRefusal($this->spell($path), $this->config()));
    }

    /** @return iterable<string, array{string}> */
    public static function writable(): iterable
    {
        yield 'a library inside the data root' => ['{root}/media/Film/Film.mkv'];
        yield 'a log the app writes' => ['{root}/logs/app.log'];
        yield 'a database the app writes' => ['{root}/databases/tabularr.db'];
        yield 'a name that only starts like the file' => ['{root}/config.json.bak/Film.mkv'];
        yield 'a name that only starts like the folder' => ['{root}/tasks-old/Evil.php'];
        yield 'somewhere else' => ['/mnt/media/Film.mkv'];
    }

    #[DataProvider('writable')]
    public function testAWriteIsLeftToThePolicyThere(string $path): void
    {
        self::assertNull(AppFileBoundary::writeRefusal($this->spell($path), $this->config()));
    }

    /**
     * A table builds one boundary and asks it for every row, so a boundary built once has to
     * answer each case as a fresh one does, refused or allowed, with the same sentence.
     */
    public function testOneBoundaryAnswersEveryCaseAsAFreshOneDoes(): void
    {
        $config = $this->config([$this->program . '/../tools-by-hand']);
        $boundary = AppFileBoundary::writeBoundary($config);
        $cases = [
            ...array_map(static fn(array $case): array => [$case[0], true], iterator_to_array(self::neverWritten())),
            ...array_map(static fn(array $case): array => [$case[0], false], iterator_to_array(self::writable())),
            ['{program}/../tools-by-hand/ffmpeg', true],
            ['{program}/../tools-by-hand-other/ffmpeg', false],
        ];

        foreach ($cases as $name => [$spelled, $refused]) {
            $path = $this->spell($spelled);
            $answer = $boundary->refusal($path);
            self::assertSame(AppFileBoundary::writeRefusal($path, $config), $answer, (string) $name);
            self::assertSame($refused, $answer !== null, (string) $name);
        }
    }

    /** The key names every input that can change while a worker runs, and nothing that does not. */
    public function testTheBoundaryKeyChangesWithEachInputThatCanMove(): void
    {
        $key = AppFileBoundary::writeBoundaryKey($this->config());
        self::assertSame($key, AppFileBoundary::writeBoundaryKey($this->config()));
        self::assertNotSame($key, AppFileBoundary::writeBoundaryKey($this->config(['/opt/hand-tools'])), 'a listed tool folder');

        AppDataRoot::setAppRootForTests($this->program . '-moved');
        self::assertNotSame($key, AppFileBoundary::writeBoundaryKey($this->config()), 'the program folder');
    }

    /** @return iterable<string, array{string}> */
    public static function refusedFolders(): iterable
    {
        yield 'the data root' => ['{root}'];
        yield 'the folder that holds it' => ['{root}/..'];
        yield 'a filesystem root' => ['{filesystem root}'];
        yield 'the tasks folder' => ['{root}/tasks'];
        yield 'a folder in the tasks folder' => ['{root}/tasks/Sub'];
        yield 'the scripts folder' => ['{root}/scripts'];
        yield 'config.json as an import source' => ['{root}/config.json'];
        yield 'the databases' => ['{root}/databases'];
        yield 'the sessions and the runtime state' => ['{root}/runtime/x'];
        yield 'the managed tools' => ['{root}/tools'];
        yield 'the program folder' => ['{program}'];
        yield 'inside the program folder' => ['{program}/web'];
        yield 'another case' => ['{ROOT}/TASKS'];
    }

    #[DataProvider('refusedFolders')]
    public function testAFolderIsRefusedAsALibraryOrAnImport(string $path): void
    {
        self::assertNotNull(AppFileBoundary::folderRefusal($this->spell($path), $this->config()));
    }

    public function testALibraryInsideTheDataRootStaysAllowed(): void
    {
        self::assertNull(AppFileBoundary::folderRefusal($this->root . '/media', $this->config()));
        self::assertNull(AppFileBoundary::folderRefusal('/mnt/media', $this->config()));
    }

    /** A data root kept beside `web/` and `bin/` is not program, as on a checkout. */
    public function testADataRootInsideTheProgramFolderIsNotProgram(): void
    {
        AppDataRoot::setAppRootForTests(dirname($this->root));

        self::assertNull(AppFileBoundary::writeRefusal($this->root . '/media/Film.mkv', $this->config()));
        self::assertNotNull(AppFileBoundary::writeRefusal(dirname($this->root) . '/web/index.php', $this->config()));
    }

    public function testALinkToTheDataRootIsRefusedAsALibrary(): void
    {
        $link = $this->root . '-link';
        if (!@symlink($this->root, $link)) {
            self::markTestSkipped('This account cannot create a link.');
        }

        try {
            self::assertNotNull(AppFileBoundary::folderRefusal($link, $this->config()));
        } finally {
            is_dir($link) && !is_link($link) ? rmdir($link) : @unlink($link);
            @rmdir($link);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherSpellings(): iterable
    {
        yield 'a device prefix' => ['//?/C:/Data/tasks', 'c:/data/tasks'];
        yield 'a dot device prefix' => ['//./C:/Data/tasks', 'c:/data/tasks'];
        yield 'a device prefix on a share' => ['//?/UNC/nas/media', '//nas/media'];
        yield 'an admin share by name' => ['//localhost/C$/Data/tasks', 'c:/data/tasks'];
        yield 'an admin share by address' => ['//127.0.0.1/c$/Data/tasks', 'c:/data/tasks'];
        yield 'an admin share by IPv6' => ['//[::1]/C$/Data/tasks', 'c:/data/tasks'];
        yield 'an NTFS stream on a folder' => ['C:/Data/tasks::$INDEX_ALLOCATION/Evil.php', 'c:/data/tasks/evil.php'];
        yield 'an NTFS stream on a file' => ['C:/Data/config.json::$DATA', 'c:/data/config.json'];
        yield 'backslashes' => ['C:\\Data\\tasks', 'c:/data/tasks'];
        yield 'a share on another machine stays itself' => ['//nas/c$/Data', '//nas/c$/data'];
    }

    #[DataProvider('otherSpellings')]
    public function testEverySpellingReadsAsOnePath(string $spelled, string $key): void
    {
        self::assertSame($key, AppFileBoundary::comparisonKey($spelled));
    }

    public function testAFolderListedForToolsIsNeverWrittenAndNoLibraryHoldsIt(): void
    {
        $tools = $this->program . '/../tools-by-hand';
        $config = $this->config([$tools]);

        self::assertNotNull(AppFileBoundary::writeRefusal($tools . '/ffmpeg', $config));
        self::assertNotNull(AppFileBoundary::folderRefusal($tools, $config));
        self::assertNotNull(AppFileBoundary::folderRefusal($tools . '/..', $config));
        self::assertNull(AppFileBoundary::writeRefusal($tools . '-other/ffmpeg', $config));
    }

    public function testAFolderOnPathIsNeverWritten(): void
    {
        $original = getenv('PATH');
        $onPath = $this->root . '-on-path';
        putenv('PATH=' . $onPath);

        try {
            self::assertNotNull(AppFileBoundary::writeRefusal($onPath . '/ffmpeg', $this->config()));
            self::assertNotNull(AppFileBoundary::folderRefusal($onPath . '/Sub', $this->config()));
            self::assertNull(AppFileBoundary::writeRefusal($onPath . '-other/ffmpeg', $this->config()));
        } finally {
            putenv($original === false ? 'PATH' : 'PATH=' . $original);
        }
    }

    /** The folder of a program on PATH is the proof, and a filesystem root would protect everything. */
    public function testAFilesystemRootOnPathProtectsNothing(): void
    {
        $original = getenv('PATH');
        putenv('PATH=' . (DIRECTORY_SEPARATOR === '\\' ? 'C:\\' : '/'));

        try {
            self::assertNull(AppFileBoundary::writeRefusal('/mnt/media/Film.mkv', $this->config()));
        } finally {
            putenv($original === false ? 'PATH' : 'PATH=' . $original);
        }
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheWindowsSystemFoldersAreRefusedAndItsTempFolderIsNot(): void
    {
        self::assertNotNull(AppFileBoundary::writeRefusal('C:/Program Files/ffmpeg/ffmpeg.exe', $this->config()));
        self::assertNotNull(AppFileBoundary::folderRefusal('C:/Windows/System32', $this->config()));
        self::assertNotNull(AppFileBoundary::folderRefusal('//localhost/C$/Windows', $this->config()));
        self::assertNull(AppFileBoundary::writeRefusal(sys_get_temp_dir() . '/php1234.tmp', $this->config()));
    }

    /** A link in a library reaches the folder by a path no spelling test can read. */
    public function testAWriteThroughALinkIsRefusedOnceTheDiskIsAsked(): void
    {
        $library = $this->root . '/media';
        $link = $library . '/way-in';
        if (!$this->linkFolder(AppDataRoot::tasksDir(), $link)) {
            self::markTestSkipped('This account cannot create a link.');
        }

        try {
            self::assertNull(AppFileBoundary::writeRefusal($link . '/Evil.php', $this->config()));
            self::assertNotNull(AppFileBoundary::diskRefusal($link . '/Evil.php', $this->config()));
            self::assertNotNull(AppFileBoundary::diskRefusal($link . '/New/Evil.php', $this->config()));
            self::assertNotNull(AppFileBoundary::folderRefusal($link . '/New', $this->config()));
            self::assertNull(AppFileBoundary::diskRefusal($library . '/Film.mkv', $this->config()));
        } finally {
            is_link($link) ? @unlink($link) : @rmdir($link);
            @rmdir($link);
        }
    }

    /** A loopback share by this machine's own address has no spelling test, so the identity answers. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnAddressOfThisMachineReachesTheFolderByIdentity(): void
    {
        $drive = strtoupper(substr((string) realpath($this->root), 0, 1));
        $address = gethostbyname((string) gethostname());
        $tail = substr(str_replace('\\', '/', (string) realpath(AppDataRoot::tasksDir())), 2);
        $share = '//' . $address . '/' . $drive . '$' . $tail;
        if (!is_dir($share)) {
            self::markTestSkipped('This machine does not answer its own admin share.');
        }

        self::assertNull(AppFileBoundary::writeRefusal($share . '/Evil.php', $this->config()));
        self::assertNotNull(AppFileBoundary::diskRefusal($share . '/Evil.php', $this->config()));
        self::assertNotNull(AppFileBoundary::folderRefusal($share, $this->config()));
    }

    /** @return iterable<string, array{string}> */
    public static function signInFolders(): iterable
    {
        yield 'the all-users Startup folder' => ['C:/ProgramData/Microsoft/Windows/Start Menu/Programs/StartUp'];
        yield 'another account\'s Startup folder' => ['C:/Users/bob/AppData/Roaming/Microsoft/Windows/Start Menu/Programs/Startup'];
        yield 'a Startup folder through the admin share' => ['//localhost/C$/Users/bob/AppData/Roaming/Microsoft/Windows/Start Menu/Programs/Startup'];
        yield 'a PowerShell profile folder' => ['C:/Users/bob/Documents/WindowsPowerShell'];
        yield 'the machine\'s SSH server folder' => ['C:/ProgramData/ssh'];
        yield 'a key folder in another case with a dropped dot' => ['C:/USERS/BOB/.SSH.'];
        yield 'a launch agents folder' => ['/Users/bob/Library/LaunchAgents'];
    }

    /** A library may sit in a sign-in folder and be read, and nothing is written into it. */
    #[DataProvider('signInFolders')]
    public function testAWriteIntoASignInFolderIsRefusedAndALibraryThereIsNot(string $folder): void
    {
        self::assertNotNull(AppFileBoundary::writeRefusal($folder . '/x.cmd', $this->config()));
        self::assertNotNull(AppFileBoundary::writeRefusal($folder, $this->config()));
        self::assertNull(AppFileBoundary::folderRefusal($folder, $this->config()));
    }

    public function testAShellProfileIsNeverWritten(): void
    {
        self::assertNotNull(AppFileBoundary::writeRefusal('/Users/bob/.zshrc', $this->config()));
        self::assertNotNull(AppFileBoundary::writeRefusal('/home/bob/.bashrc', $this->config()));
        self::assertNull(AppFileBoundary::writeRefusal('/home/bob/Film.bashrc.mkv', $this->config()));
    }

    /** A table's boundary, built once, refuses a sign-in folder with the sentence a fresh one gives. */
    public function testOneBoundaryRefusesASignInFolderAsAFreshOneDoes(): void
    {
        $boundary = AppFileBoundary::writeBoundary($this->config());
        foreach (self::signInFolders() as $name => [$folder]) {
            $answer = $boundary->refusal($folder . '/x.cmd');
            self::assertNotNull($answer, $name);
            self::assertSame(AppFileBoundary::writeRefusal($folder . '/x.cmd', $this->config()), $answer, $name);
        }
    }

    /** The machine's SSH server folder has no spelling rule of its own, so the environment names it. */
    public function testTheSshServerFolderTheEnvironmentNamesIsNeverWritten(): void
    {
        $programData = $this->root . '-pd';
        mkdir($programData . '/ssh', 0777, true);
        $original = getenv('ProgramData');
        putenv('ProgramData=' . $programData);

        try {
            self::assertNotNull(AppFileBoundary::writeRefusal($programData . '/ssh/administrators_authorized_keys', $this->config()));
            self::assertNotNull(AppFileBoundary::writeBoundary($this->config())->refusal($programData . '/ssh/administrators_authorized_keys'));
            self::assertNull(AppFileBoundary::writeRefusal($programData . '/sshd-media/Film.mkv', $this->config()));
        } finally {
            putenv($original === false ? 'ProgramData' : 'ProgramData=' . $original);
            self::removeTemporaryTree($programData);
        }
    }

    /** A link in a library to a sign-in folder is seen once the disk is asked. */
    public function testAWriteThroughALinkToASignInFolderIsRefusedOnceTheDiskIsAsked(): void
    {
        $programData = $this->root . '-pd';
        mkdir($programData . '/ssh', 0777, true);
        $link = $this->root . '/media/keys';
        if (!$this->linkFolder($programData . '/ssh', $link)) {
            self::removeTemporaryTree($programData);
            self::markTestSkipped('This account cannot create a link.');
        }
        $original = getenv('ProgramData');
        putenv('ProgramData=' . $programData);

        try {
            self::assertNull(AppFileBoundary::writeRefusal($link . '/administrators_authorized_keys', $this->config()));
            self::assertNotNull(AppFileBoundary::diskRefusal($link . '/administrators_authorized_keys', $this->config()));
            self::assertNull(AppFileBoundary::diskRefusal($this->root . '/media/Film.mkv', $this->config()));
        } finally {
            putenv($original === false ? 'ProgramData' : 'ProgramData=' . $original);
            is_link($link) ? @unlink($link) : @rmdir($link);
            @rmdir($link);
            self::removeTemporaryTree($programData);
        }
    }

    /** The machine's own address names the SSH server folder by a spelling only its identity gives away. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAnAddressOfThisMachineReachesASignInFolderByIdentity(): void
    {
        $programData = $this->root . '-pd';
        mkdir($programData . '/ssh', 0777, true);
        $real = str_replace('\\', '/', (string) realpath($programData . '/ssh'));
        $share = '//' . gethostbyname((string) gethostname()) . '/' . strtoupper($real[0]) . '$' . substr($real, 2);
        $original = getenv('ProgramData');
        putenv('ProgramData=' . $programData);

        try {
            if (!is_dir($share)) {
                self::markTestSkipped('This machine does not answer its own admin share.');
            }
            self::assertNull(AppFileBoundary::writeRefusal($share . '/administrators_authorized_keys', $this->config()));
            self::assertNotNull(AppFileBoundary::diskRefusal($share . '/administrators_authorized_keys', $this->config()));
        } finally {
            putenv($original === false ? 'ProgramData' : 'ProgramData=' . $original);
            self::removeTemporaryTree($programData);
        }
    }

    /** @param list<string> $trustedFolders */
    private function config(array $trustedFolders = []): Config
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingStringList')->willReturn($trustedFolders);

        return $config;
    }

    /** A symlink, or a junction on a Windows account that may not create one. */
    private function linkFolder(string $target, string $link): bool
    {
        if (@symlink($target, $link)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $target)) . ' 2>NUL', $output, $code);

        return $code === 0;
    }

    private function spell(string $path): string
    {
        return strtr($path, [
            '{root}'      => $this->root,
            '{ROOT}'      => strtoupper($this->root),
            '{backslash}' => str_replace('/', '\\', $this->root),
            '{program}'   => $this->program,
            '{filesystem root}' => ($this->root[1] ?? '') === ':' ? substr($this->root, 0, 3) : '/',
        ]);
    }

    public function testPathsThatDifferInAByteCompareAsTwo(): void
    {
        self::assertNotSame(AppFileBoundary::comparisonKey("/data/\xE8"), AppFileBoundary::comparisonKey("/data/\xE9"));
    }
}
