<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\SetAsideFile;
use App\Backup\SetAsideFiles;
use App\Backup\SetAsideFolder;
use App\Config\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The files Tabularr set aside under a `.set-aside-` name, which Settings > Backups lists and lets a
 * person delete, and nothing else.
 *
 * Each case builds a data folder with its databases folder in a temporary folder, with the files a
 * downgrade and its restore leave there beside the live databases.
 */
final class SetAsideFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $data;

    private string $databases;

    protected function setUp(): void
    {
        $this->data = $this->createTemporaryDirectory('set-aside');
        $this->databases = $this->data . '/databases';
        mkdir($this->databases);
        foreach ([
            'tabularr.db' => 100, 'tabularr.db-wal' => 10, 'tabularr.db-shm' => 5, 'tabularr.db.lock' => 0,
            'runtime.db' => 50, 'runtime.db.lock' => 0,
            'tabularr.db.set-aside-20261219-000021' => 1000, 'tabularr.db.set-aside-20261219-000021-wal' => 200, 'tabularr.db.set-aside-20261219-000021-shm' => 32,
            'runtime.db.set-aside-20261219-000021' => 300, 'runtime.db.set-aside-20261219-000021-journal' => 7,
            'tabularr.db.set-aside-20261219-000021-2' => 400,
            'tabularr.db.staging-0123456789ab.db' => 9,
        ] as $name => $bytes) {
            file_put_contents($this->databases . '/' . $name, str_repeat('x', $bytes));
        }
        file_put_contents($this->data . '/config.json', '{}');
        file_put_contents($this->data . '/config.json.set-aside-20261218-235959', str_repeat('x', 40));
    }

    /** Every set-aside file of both databases and of config.json, with its sidecars counted in its size, newest first. */
    public function testItListsEverySetAsideFileWithItsSidecars(): void
    {
        $listed = array_map(
            static fn(SetAsideFile $file): array => [$file->folder, $file->name, $file->base, $file->setAsideAt, $file->bytes],
            $this->files()->all(),
        );

        self::assertSame([
            [SetAsideFolder::Databases, 'runtime.db.set-aside-20261219-000021', 'runtime.db', '2026-12-19 00:00:21', 307],
            [SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021', 'tabularr.db', '2026-12-19 00:00:21', 1232],
            [SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021-2', 'tabularr.db', '2026-12-19 00:00:21', 400],
            [SetAsideFolder::Data, 'config.json.set-aside-20261218-235959', 'config.json', '2026-12-18 23:59:59', 40],
        ], $listed);
    }

    public function testNoSetAsideFileListsNothing(): void
    {
        foreach (glob($this->databases . '/*.set-aside-*') ?: [] as $file) {
            unlink($file);
        }
        unlink($this->data . '/config.json.set-aside-20261218-235959');

        self::assertSame([], $this->files()->all());
    }

    /** A delete takes the file and its own sidecars, and leaves every other file. */
    public function testADeleteTakesTheFileAndItsSidecarsOnly(): void
    {
        $result = $this->files()->delete(SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach (['', '-wal', '-shm'] as $sidecar) {
            self::assertFileDoesNotExist($this->databases . '/tabularr.db.set-aside-20261219-000021' . $sidecar);
        }
        foreach (['tabularr.db', 'tabularr.db-wal', 'tabularr.db-shm', 'tabularr.db.lock', 'runtime.db', 'tabularr.db.set-aside-20261219-000021-2', 'runtime.db.set-aside-20261219-000021'] as $kept) {
            self::assertFileExists($this->databases . '/' . $kept);
        }
    }

    public function testASetAsideSettingsFileIsDeletedFromTheDataFolder(): void
    {
        self::assertTrue($this->files()->delete(SetAsideFolder::Data, 'config.json.set-aside-20261218-235959')->isSuccess());
        self::assertFileDoesNotExist($this->data . '/config.json.set-aside-20261218-235959');
        self::assertFileExists($this->data . '/config.json');
    }

    /** @return iterable<string, array{SetAsideFolder, string}> */
    public static function namesOutsideTheSetAsideNames(): iterable
    {
        yield 'the database' => [SetAsideFolder::Databases, 'tabularr.db'];
        yield 'the runtime database' => [SetAsideFolder::Databases, 'runtime.db'];
        yield 'a lock file' => [SetAsideFolder::Databases, 'tabularr.db.lock'];
        yield 'a sidecar of the database' => [SetAsideFolder::Databases, 'tabularr.db-wal'];
        yield 'a sidecar of a set-aside file' => [SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021-wal'];
        yield 'a staging copy' => [SetAsideFolder::Databases, 'tabularr.db.staging-0123456789ab.db'];
        yield 'a path out of the folder' => [SetAsideFolder::Databases, '../config.json.set-aside-20261218-235959'];
        yield 'an absolute path' => [SetAsideFolder::Databases, '/etc/passwd.set-aside-20261219-000021'];
        yield 'the settings file' => [SetAsideFolder::Data, 'config.json'];
        yield 'a name with no date' => [SetAsideFolder::Databases, 'tabularr.db.set-aside-'];
        yield 'a file in the other folder' => [SetAsideFolder::Data, 'tabularr.db.set-aside-20261219-000021'];
    }

    /** A name that is not a set-aside name Tabularr makes, in its folder, is refused and nothing is deleted. */
    #[DataProvider('namesOutsideTheSetAsideNames')]
    public function testADeleteOutsideTheSetAsideNamesIsRefused(SetAsideFolder $folder, string $name): void
    {
        $before = $this->everyFile();

        $result = $this->files()->delete($folder, $name);

        self::assertTrue($result->isFailure());
        self::assertSame($before, $this->everyFile());
    }

    /** @return list<string> */
    private function everyFile(): array
    {
        $files = array_merge(glob($this->databases . '/*') ?: [], glob($this->data . '/*') ?: []);
        sort($files);

        return $files;
    }

    /**
     * A databases folder that is the data folder itself, as a db_dir set to the data folder makes
     * it, lists each set-aside file once, under the databases folder.
     */
    public function testADatabasesFolderThatIsTheDataFolderListsEachFileOnce(): void
    {
        $this->databases = $this->data . '/';

        $listed = array_map(static fn(SetAsideFile $file): array => [$file->folder, $file->name], $this->files()->all());

        self::assertSame([[SetAsideFolder::Databases, 'config.json.set-aside-20261218-235959']], $listed);
    }

    private function files(): SetAsideFiles
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->databases);
        $config->method('getConfigJsonPath')->willReturn($this->data . '/config.json');

        return new SetAsideFiles($config);
    }
}
