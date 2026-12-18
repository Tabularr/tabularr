<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\InstallContents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

final class InstallContentsTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('install-contents-', '.json');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** @return iterable<string, array{0: string, 1: bool|null}> */
    public static function settingsFiles(): iterable
    {
        yield 'a fresh install' => ['{"server":{"port":7676}}', false];
        yield 'empty lists' => ['{"libraries":[],"connections":{}}', false];
        yield 'a library' => ['{"libraries":[{"name":"Movies","path":"/media/movies"}]}', true];
        yield 'a connection' => ['{"connections":{"radarr":{"url":"http://radarr:7878"}}}', true];
        yield 'a byte order mark' => ["\u{FEFF}" . '{"libraries":[{"name":"Movies"}]}', true];
        yield 'a file that is not JSON' => ['{"libraries":', null];
        yield 'a JSON value that is not a document' => ['"text"', null];
    }

    #[DataProvider('settingsFiles')]
    public function testAnInstallHoldsDataWhenItHasALibraryOrAConnection(string $contents, ?bool $holds): void
    {
        file_put_contents($this->path, $contents);

        self::assertSame($holds, InstallContents::holdsData($this->path));
    }

    /**
     * Since the database is the one store of the libraries and the connections, config.json names
     * neither, and the copy beside it says what the install holds. A copy that does not read counts
     * as holding data, as a settings file that does not read does.
     */
    public function testAnInstallHoldsDataWhenTheCopyBesideItsSettingsHasALibraryOrAConnection(): void
    {
        $root = $this->createTemporaryDirectory('install-contents');
        $config = $root . '/config.json';
        $copy = $root . '/' . \App\Config\Writing\LibrariesAndConnectionsCopy::FILE_NAME;
        file_put_contents($config, '{"schema_version":5,"global_config":{"db_dir":""}}');
        self::assertFalse(InstallContents::holdsData($config));

        file_put_contents($copy, '{"format":1,"connections":{},"libraries":[]}');
        self::assertFalse(InstallContents::holdsData($config));

        file_put_contents($copy, '{"format":1,"connections":{},"libraries":[{"id":"movies","name":"Movies","paths":[]}]}');
        self::assertTrue(InstallContents::holdsData($config));

        file_put_contents($copy, '{"format":1,"connections":{"radarr":{"type":"radarr"}},"libraries":[]}');
        self::assertTrue(InstallContents::holdsData($config));

        file_put_contents($copy, '{"format":1,');
        self::assertNull(InstallContents::holdsData($config));
    }

    /** An install that has not written its settings file yet holds nothing. */
    public function testAnInstallWithoutASettingsFileHoldsNothing(): void
    {
        self::assertFalse(InstallContents::holdsData($this->path));
    }
}
