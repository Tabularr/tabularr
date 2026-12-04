<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Library\Access\TaskTargetRefusalList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedDirectoriesConfig;

/**
 * The folders a task may never run on outside every library.
 *
 * Every case is stated on both path styles, because the list judges a path by its own form
 * and a Windows host and a Linux host must refuse the same things.
 */
final class TaskTargetRefusalListTest extends TestCase
{
    private const string POSIX_DATA_ROOT = '/var/lib/tabularr';
    private const string WINDOWS_DATA_ROOT = 'C:/ProgramData/Tabularr';

    public function testSystemDirectoriesFollowEnvironmentPathsAndIgnoreBlankAndFilesystemRoots(): void
    {
        $variables = ['SystemRoot', 'windir', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432'];
        $saved = [];
        foreach ($variables as $variable) {
            $saved[$variable] = getenv($variable);
            putenv($variable . '=');
        }
        try {
            putenv('SystemRoot=Q:/CustomOS');
            putenv('ProgramFiles=Q:/Programs');
            putenv('windir=Q:/');
            $list = $this->posixList();
            self::assertNotNull($list->refusal('Q:/CustomOS/System32'));
            self::assertNotNull($list->refusal('Q:/Programs/Tool'));
            self::assertNull($list->refusal('Q:/Downloads'));
            self::assertNull($list->refusal('/downloads'));
            self::assertNotNull($list->refusal('  relative  '));
            self::assertNotNull($list->refusal('prefixQ:/relative'));
        } finally {
            foreach ($saved as $variable => $value) {
                putenv($value === false ? $variable : $variable . '=' . $value);
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusedTargets(): iterable
    {
        yield 'the posix root' => ['/', 'root of a filesystem'];
        yield 'a drive root' => ['D:\\', 'root of a filesystem'];
        yield 'a bare drive' => ['D:', 'root of a filesystem'];
        yield 'a share root' => ['\\\\nas\\media', 'root of a filesystem'];
        yield 'traversal to the root' => ['/downloads/../..', 'root of a filesystem'];
        yield 'etc' => ['/etc', 'operating system directory /etc'];
        yield 'under usr' => ['/usr/share/fonts', 'operating system directory /usr'];
        yield 'traversal into etc' => ['/downloads/../etc/ssl', 'operating system directory /etc'];
        yield 'dev' => ['/dev', 'operating system directory /dev'];
        yield 'the windows directory' => ['C:\\Windows', 'operating system directory C:/Windows'];
        yield 'the windows directory in another case' => ['c:/WINDOWS/System32', 'operating system directory C:/Windows'];
        yield 'program files' => ['C:\\Program Files\\MKVToolNix', 'operating system directory C:/Program Files'];
        yield 'program files x86' => ['C:/Program Files (x86)/Steam', 'operating system directory C:/Program Files (x86)'];
        yield 'a relative path' => ['downloads/complete', 'not an absolute path'];
        yield 'the empty string' => ['', 'not an absolute path'];
    }

    #[DataProvider('refusedTargets')]
    public function testARefusedTargetIsNamed(string $target, string $reason): void
    {
        $refusal = $this->posixList()->refusal($target);

        self::assertNotNull($refusal);
        self::assertStringContainsString($reason, $refusal);
    }

    /** @return iterable<string, array{0: string}> */
    public static function allowedTargets(): iterable
    {
        yield 'a posix downloads folder' => ['/downloads/complete'];
        yield 'a folder whose name starts like etc' => ['/etcetera/subs'];
        yield 'a folder named like a system directory deeper down' => ['/srv/usr/subs'];
        yield 'a windows downloads folder' => ['T:\\qbittorrent\\Shows'];
        yield 'a folder beside the windows directory' => ['C:/WindowsApps2/subs'];
        // Windows asks the network for a share's host, and gives this one up within seconds.
        yield 'a share folder' => ['//0.0.0.0/media/downloads'];
    }

    #[DataProvider('allowedTargets')]
    public function testAnOrdinaryFolderIsAllowed(string $target): void
    {
        self::assertNull($this->posixList()->refusal($target));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function appDirectoryTargets(): iterable
    {
        yield 'the data root' => [self::POSIX_DATA_ROOT, "inside Tabularr's data root"];
        yield 'inside the data root' => [self::POSIX_DATA_ROOT . '/runtime/uploads', "inside Tabularr's data root"];
        yield 'a folder holding the data root' => ['/var/lib', "holds Tabularr's data root"];
        yield 'the database directory' => ['/srv/db', "inside Tabularr's database directory /srv/db"];
        yield 'the backup directory' => ['/srv/backups/2026', "inside Tabularr's backup directory /srv/backups"];
        yield 'the log directory' => ['/srv/logs', "inside Tabularr's log directory"];
        yield 'the temp directory' => ['/scratch/tmp', "inside Tabularr's temp directory"];
        yield 'the transcode directory' => ['/scratch/hls/x', "inside Tabularr's transcode directory"];
        yield 'the trash directory' => ['/mnt/media/.trash/Clean Subtitle Files', 'inside the trash directory'];
        yield 'a folder holding the trash directory' => ['/mnt/media', 'holds the trash directory'];
    }

    #[DataProvider('appDirectoryTargets')]
    public function testTheAppsDirectoriesAndTheTrashAreRefused(string $target, string $reason): void
    {
        $refusal = $this->posixList()->refusal($target);

        self::assertNotNull($refusal);
        self::assertStringContainsString($reason, $refusal);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function windowsAppDirectoryTargets(): iterable
    {
        yield 'the data root' => ['C:\\ProgramData\\Tabularr', "inside Tabularr's data root"];
        yield 'the data root in another case' => ['c:/programdata/tabularr/logs', "inside Tabularr's data root"];
        yield 'a folder holding the data root' => ['C:\\ProgramData', "holds Tabularr's data root"];
        yield 'the trash directory' => ['E:\\Media\\.trash', 'inside the trash directory'];
    }

    #[DataProvider('windowsAppDirectoryTargets')]
    public function testTheAppsDirectoriesAreRefusedOnWindowsPaths(string $target, string $reason): void
    {
        $refusal = $this->windowsList()->refusal($target);

        self::assertNotNull($refusal);
        self::assertStringContainsString($reason, $refusal);
    }

    public function testATrashDirectoryLeftBlankRefusesNothing(): void
    {
        $list = new TaskTargetRefusalList(new FixedDirectoriesConfig(self::POSIX_DATA_ROOT));

        self::assertNull($list->refusal('/mnt/media/downloads'));
    }

    private function posixList(): TaskTargetRefusalList
    {
        return new TaskTargetRefusalList(new FixedDirectoriesConfig(self::POSIX_DATA_ROOT, [
            'db'        => '/srv/db',
            'dbBackup'  => '/srv/backups',
            'log'       => '/srv/logs',
            'temp'      => '/scratch/tmp',
            'transcode' => '/scratch/hls',
            'trash'     => '/mnt/media/.trash',
        ]));
    }

    private function windowsList(): TaskTargetRefusalList
    {
        return new TaskTargetRefusalList(new FixedDirectoriesConfig(self::WINDOWS_DATA_ROOT, [
            'trash' => 'E:\\Media\\.trash',
        ]));
    }
}
