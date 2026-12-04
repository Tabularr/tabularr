<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppDataRoot;
use App\Config\Config;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins how {@see Config} resolves directories against the data root: every dir
 * getter lands under the root, config.json is seeded on first boot (from an
 * in-tree config.json when one exists, else from the bundled template), and the
 * `global_config.data_dir` key is ignored. The file lives inside the root, so
 * honoring it would be circular.
 *
 * The seeding tests carry the load-bearing rule: a seeded config must never
 * pin a directory outside the root, or the defaulted layout silently does
 * nothing on exactly the installs that most need it.
 */
final class ConfigDataRootTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempBase;

    protected function setUp(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        $this->tempBase = $this->createTemporaryDirectory('dataroot');
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testAllDirGettersResolveUnderTheDataRoot(): void
    {
        $root = $this->enterDataRoot('root');
        $this->writeConfig($root . '/config.json', ['global_config' => []]);

        $config = new Config([], $root . '/config.json');

        $this->assertSame($root, $config->getDataDir());
        $this->assertSame($root . '/logs', $config->getLogDir());
        $this->assertSame($root . '/databases', $config->getDbDir());
        $this->assertSame($root . '/backups', $config->getDbBackupDir());
        $this->assertSame($root . '/temp', $config->getTempDir());
        $this->assertSame($root . '/transcode', $config->getTranscodeDir());
        $this->assertStringStartsWith($root . '/logs/', $config->getMainLogFile());
    }

    public function testExplicitDirOverridesStillBeatTheDataRoot(): void
    {
        $root = $this->enterDataRoot('root');
        $this->writeConfig($root . '/config.json', ['global_config' => [
            'log_dir' => '/mnt/fast/logs',
            'db_dir'  => '/mnt/fast/db',
        ]]);

        $config = new Config([], $root . '/config.json');

        $this->assertSame('/mnt/fast/logs', $config->getLogDir());
        $this->assertSame('/mnt/fast/db', $config->getDbDir());
        $this->assertSame($root . '/temp', $config->getTempDir());
        $this->assertSame($root . '/transcode', $config->getTranscodeDir());
    }

    /**
 * The inner `transcode/` folder exists to keep a directory the USER named clean:
 * it may be a scratch volume they also keep other things on, so the app confines
 * its segments to one folder inside it. The data-root default IS the app's own
 * `transcode/` directory, so repeating the segment there yields the nonsense path
 * `…/data/transcode/transcode/hls`. Visible to anyone who opens the data root.
 */
    public function testTheDefaultTranscodeRootDoesNotRepeatItsOwnFolderName(): void
    {
        $root = $this->enterDataRoot('root');
        $this->writeConfig($root . '/config.json', ['global_config' => []]);

        $config = new Config([], $root . '/config.json');

        $this->assertSame(
            $config->getTranscodeDir() . DIRECTORY_SEPARATOR . 'hls',
            $config->getTranscodeHlsDir(),
        );
    }

    public function testAConfiguredTranscodeDirKeepsItsOwnTranscodeSubfolder(): void
    {
        $root = $this->enterDataRoot('root');
        $this->writeConfig($root . '/config.json', ['global_config' => [
            'transcode_dir' => '/mnt/scratch',
        ]]);

        $config = new Config([], $root . '/config.json');

        $this->assertSame('/mnt/scratch', $config->getTranscodeDir());
        $this->assertSame(
            '/mnt/scratch' . DIRECTORY_SEPARATOR . 'transcode' . DIRECTORY_SEPARATOR . 'hls',
            $config->getTranscodeHlsDir(),
        );
    }

    public function testDataDirKeyIsIgnored(): void
    {
        $root = $this->enterDataRoot('root');
        $this->writeConfig($root . '/config.json', ['global_config' => [
            'data_dir' => $this->tempBase . '/somewhere-else',
        ]]);

        $config = new Config([], $root . '/config.json');

        $this->assertSame($root, $config->getDataDir());
        $this->assertSame($root . '/logs', $config->getLogDir());
    }

    public function testFirstBootSeedsConfigJsonFromAnInTreeConfig(): void
    {
        $inTree = $this->tempBase . '/in-tree-config.json';
        $this->writeConfig($inTree, ['global_config' => [
            'log_dir'   => '/old/install/logs',
            'db_dir'    => '/old/install/databases',
            'data_dir'  => '/old/install',
            'trash_dir' => '/media/trash',
            'libraries' => ['/media/movies'],
        ]]);

        $root = $this->tempBase . '/fresh-root';
        putenv(AppDataRoot::ENV_VAR . '=' . $root);
        AppDataRoot::setSeedConfigPathForTests($inTree);

        // Null path: Config resolves {root}/config.json itself and must create the
        // root directory and seed the file in one boot.
        $config = new Config([]);

        $this->assertSame($root . '/config.json', $config->getConfigJsonPath());
        $this->assertFileExists($root . '/config.json');

        // Settings carry over...
        $seeded = json_decode((string) file_get_contents($root . '/config.json'), true);
        $this->assertIsArray($seeded);
        $this->assertArrayHasKey('global_config', $seeded);
        $this->assertIsArray($seeded['global_config']);
        $this->assertSame(['/media/movies'], $seeded['global_config']['libraries'] ?? null);

        // ...but the old install's directories do not: everything lands in the root.
        $this->assertSame($root . '/logs', $config->getLogDir());
        $this->assertSame($root . '/databases', $config->getDbDir());
        $this->assertSame($root, $config->getDataDir());

        // Except trash, which belongs on the media filesystem.
        $this->assertSame('/media/trash', $config->getTrashDir());
    }

    public function testFirstBootSeedsConfigJsonFromTheBundledTemplate(): void
    {
        $root = $this->enterDataRoot('template-root');

        $config = new Config([]);

        $this->assertFileExists($root . '/config.json');
        $this->assertSame($root . '/logs', $config->getLogDir());
        $this->assertSame($root . '/databases', $config->getDbDir());
        $this->assertSame($root . '/temp', $config->getTempDir());
    }

    /** Pin the root at a temp dir with no in-tree config to seed from. */
    private function enterDataRoot(string $name): string
    {
        $root = $this->tempBase . '/' . $name;
        putenv(AppDataRoot::ENV_VAR . '=' . $root);
        AppDataRoot::setSeedConfigPathForTests($this->tempBase . '/no-seed/config.json');
        if (!is_dir($root)) {
            mkdir($root, 0775, true);
        }

        return $root;
    }

    /** @param array<string, mixed> $document */
    private function writeConfig(string $path, array $document): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
    }
}
