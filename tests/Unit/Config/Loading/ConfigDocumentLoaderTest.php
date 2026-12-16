<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Models\LogLevel;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\ConfigBootstrapRace;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives {@see ConfigDocumentLoader::load} against real files on disk. It is the single "open
 * config.json" step shared by both the boot path and the save path, so its contract. Decode a
 * JSON object, strip a UTF-8 BOM first, optionally bootstrap from a template when the file is
 * missing. Has to hold against the real filesystem and the real json_decode, not a mock.
 *
 * Pinned: a valid document decodes to the expected array; a leading UTF-8 BOM is stripped so the
 * decode still succeeds (the reason the loader exists rather than a bare json_decode); malformed
 * JSON and JSON that decodes to a scalar are typed failures; a missing file with no template is a
 * not-found failure; and a missing file WITH a template is materialised from that template.
 */
final class ConfigDocumentLoaderTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    use CreatesTemporaryDirectories;

    private string $tempDir;

    private ConfigDocumentLoader $loader;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('configdoc');
        $this->loader = new ConfigDocumentLoader();
    }

    private function writeFile(string $name, string $contents): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    // happy path

    public function testDecodesAValidJsonObject(): void
    {
        $path = $this->writeFile('config.json', '{"name":"media","port":8811,"nested":{"a":1}}');

        $result = $this->loader->load($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['name' => 'media', 'port' => 8811, 'nested' => ['a' => 1]], $result->getValue());
    }

    public function testStripsALeadingUtf8BomBeforeDecoding(): void
    {
        // Some editors prepend a UTF-8 BOM; json_decode chokes on it. The loader must strip it so
        // the decode still succeeds. Without the strip this would be an invalid-JSON failure.
        $path = $this->writeFile('bom.json', "\xEF\xBB\xBF" . '{"ok":true}');

        $result = $this->loader->load($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['ok' => true], $result->getValue());
    }

    public function testDoesNotCorruptAKeyThatLegitimatelyStartsAfterNoBom(): void
    {
        // A normal file (no BOM) must be decoded whole. Guards a mutant that always drops the
        // first three bytes.
        $path = $this->writeFile('plain.json', '{"first":"value"}');

        $result = $this->loader->load($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['first' => 'value'], $result->getValue());
    }

    // decode failures

    public function testMalformedJsonIsAnInvalidJsonFailure(): void
    {
        $path = $this->writeFile('bad.json', '{ this is not json ]');

        $result = $this->loader->load($path);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidJsonFailure());
    }

    /**
 * Round 8-b. Both decode failures are `invalidJsonFailure`, so the *type* cannot tell
 * "this file is not JSON" from "this file is JSON but not an object". Only the
 * message can, and it is the half an operator acts on. Kills `82:ReturnRemoval`,
 * which drops the parse-error return and lets a malformed file fall through to the
 * wrong diagnosis.
 */
    public function testMalformedJsonSaysItCouldNotBeParsedRatherThanThatItIsNotAnObject(): void
    {
        $path = $this->writeFile('bad.json', '{ this is not json ]');

        $result = $this->loader->load($path);

        self::assertTrue($result->isInvalidJsonFailure());
        self::assertStringContainsString('Tabularr cannot read its settings file, ' . PathNormalizer::forDisplay($path) . ': ' . JsonErrorText::of('{ this is not json ]') . '.', (string) $result->getMessage());
    }

    /**
     * A setting that holds a NUL byte, which JSON writes as `\u0000`, refuses the file as one that
     * cannot be read and names the setting, because a value left out could move the databases to
     * the default folder, and a person corrects a hand-edited file once.
     */
    public function testASettingWithANulByteRefusesTheFileAndNamesTheSetting(): void
    {
        $path = $this->writeFile('setting-with-the-byte.json', '{"global_config":{"db_dir":"/var/lib/tabularr\u0000x"},"libraries":[]}');

        $result = $this->loader->load($path);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertSame(
            'Tabularr cannot read its settings file, ' . PathNormalizer::forDisplay($path) . ': the setting `global_config[db_dir]` holds a NUL byte, which no setting can hold.'
            . ' Correct the file, or put a backup of it back, and start Tabularr again.',
            $result->getMessage(),
        );
    }

    public function testJsonThatDecodesToAScalarIsAnInvalidJsonFailure(): void
    {
        // Valid JSON, but not an object/array. The loader requires an array document.
        $path = $this->writeFile('scalar.json', '42');

        $result = $this->loader->load($path);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidJsonFailure());
    }

    // missing file, no template

    public function testMissingFileWithoutTemplateIsANotFoundFailure(): void
    {
        $result = $this->loader->load($this->tempDir . '/absent.json');

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileNotFoundFailure());
    }

    // missing file, bootstrap from template

    public function testMissingFileIsMaterialisedFromTheTemplateThenLoaded(): void
    {
        $templatePath = $this->writeFile('config.template.json', '{"seeded":"from-template"}');
        $configPath = $this->tempDir . '/config.json';
        self::assertFileDoesNotExist($configPath);

        $result = $this->loader->load($configPath, $templatePath);

        // The decoded document comes from the template…
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['seeded' => 'from-template'], $result->getValue());
        // …and the config file was actually created on disk (bootstrap side effect).
        self::assertFileExists($configPath);
        self::assertSame('{"seeded":"from-template"}', file_get_contents($configPath));
    }

    public function testMissingFileWithMissingTemplateIsANotFoundFailure(): void
    {
        $result = $this->loader->load($this->tempDir . '/config.json', $this->tempDir . '/no-such-template.json');

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileNotFoundFailure());
    }

    public function testABootstrappedConfigIsCreatedOwnerOnly(): void
    {
        // config.json carries API keys and the Mercure secrets, so the file the
        // app creates for itself must not be readable by anyone else. An
        // install that has never been hand-chmod'd has to be safe by default.
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permission bits are not represented on Windows.');
        }

        $configPath = $this->tempDir . '/fresh-root/config.json';
        $templatePath = $this->writeFile('config.template.json', '{"seeded":"from-template"}');

        $result = $this->loader->load($configPath, $templatePath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($configPath);
        self::assertSame('0600', substr(sprintf('%o', (int) fileperms($configPath)), -4));
        // The root the loader had to create is owner-only too: it goes on to
        // hold the databases and the logs.
        self::assertSame('0700', substr(sprintf('%o', (int) fileperms(dirname($configPath))), -4));
    }

    public function testExistingFileIsNotOverwrittenByTheTemplate(): void
    {
        // When the config file already exists the template is irrelevant. The existing content
        // wins and the template is never consulted.
        $configPath = $this->writeFile('config.json', '{"existing":"kept"}');
        $templatePath = $this->writeFile('config.template.json', '{"seeded":"from-template"}');

        $result = $this->loader->load($configPath, $templatePath);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['existing' => 'kept'], $result->getValue());
        self::assertSame('{"existing":"kept"}', file_get_contents($configPath));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheLosingBootstrapReadsTheWinnersDocument(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/config_bootstrap_race.php';
        $seed = $this->writeFile('seed.json', '{"loser":"seed"}');
        $path = $this->tempDir . '/config.json';

        $result = $this->loader->load($path, $seed);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('{"winner":"keep"}', file_get_contents($path));
        self::assertSame(['winner' => 'keep'], $result->getValue());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheLosingBootstrapWaitsForTheWinnersReservedFileToBeFilled(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/config_bootstrap_race.php';
        ConfigBootstrapRace::$deferWrite = true;
        $seed = $this->writeFile('seed.json', '{"loser":"seed"}');
        $path = $this->tempDir . '/config.json';

        $result = $this->loader->load($path, $seed);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([25_000], ConfigBootstrapRace::$waits);
        self::assertSame('{"winner":"keep"}', file_get_contents($path));
        self::assertSame(['winner' => 'keep'], $result->getValue());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnAlreadyPresentEmptyFileWaitsForTheWinnersDocument(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/config_bootstrap_race.php';
        $path = $this->writeFile('config.json', '');
        ConfigBootstrapRace::$pendingPath = $path;

        $result = $this->loader->load($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([25_000], ConfigBootstrapRace::$waits);
        self::assertSame('{"winner":"keep"}', file_get_contents($path));
        self::assertSame(['winner' => 'keep'], $result->getValue());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFileThatStaysEmptyFailsAfterTwoSecondsAndNamesTheFile(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/config_bootstrap_race.php';
        $path = $this->writeFile('config.json', '');

        $result = $this->loader->load($path);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Config file is empty after waiting 2 seconds: ' . PathNormalizer::forDisplay($path), $result->getMessage());
        self::assertSame(array_fill(0, 80, 25_000), ConfigBootstrapRace::$waits);
        self::assertSame(2_000_000, ConfigBootstrapRace::$elapsedMicroseconds);
        self::assertSame('', file_get_contents($path));
    }

    // First boot on a data root that does not exist yet

    /**
 * The loader creates the config's parent directory before writing into it. This is
 * the very first thing a fresh install does, before `DirectoryValidator` runs.
 *
 * {@see testABootstrappedConfigIsCreatedOwnerOnly()} is the only test that reached
 * this branch and it `markTestSkipped`s on Windows, so on a Windows host the whole
 * directory-creation guard was unexecuted: six mutants on that one line survived.
 * This asserts the behavior that is true on every platform. The permission bits
 * stay in the POSIX-only test above.
 *
 * Kills `113:LogicalAnd` (both), `113:LogicalAndAllSubExprNegation` and
 * `113:LogicalNot` (all three), each of which either refuses a root it should create
 * or claims failure after creating one.
 */
    public function testTheConfigsParentDirectoryIsCreatedWhenItDoesNotExistYet(): void
    {
        $root = $this->tempDir . '/fresh-root';
        $configPath = $root . '/config.json';
        $templatePath = $this->writeFile('config.template.json', '{"seeded":"from-template"}');
        self::assertDirectoryDoesNotExist($root);

        try {
            $result = $this->loader->load($configPath, $templatePath);

            self::assertTrue($result->isSuccess(), (string) $result->getMessage());
            self::assertDirectoryExists($root);
            self::assertFileExists($configPath);
            self::assertSame(['seeded' => 'from-template'], $result->getValue());
        } finally {
            @unlink($configPath);
            @rmdir($root);
        }
    }

    /**
 * A seed template must not pin the new install to the directories of whatever
 * machine produced it: `data_dir` is dropped outright and every per-directory key is
 * blanked, so each resolves to its default under the new data root.
 *
 * Every existing bootstrap test seeds `{"seeded":"from-template"}`, which has no
 * `global_config` at all and so returns down the early-exit. Leaving the whole
 * sanitization unexecuted. Kills `169:LogicalNot` (both) and
 * `169:LogicalOrAllSubExprNegation`, which take that early exit for a document that
 * does carry a `global_config` and copy the pinned paths through verbatim.
 */
    public function testASeedTemplatesPinnedDirectoriesAreStrippedBeforeItIsWritten(): void
    {
        $templatePath = $this->writeFile('config.template.json', json_encode([
            'global_config' => [
                'data_dir'       => 'D:/someone-elses-box/data',
                'log_dir'        => 'D:/someone-elses-box/logs',
                'db_dir'         => 'D:/someone-elses-box/databases',
                'db_backup_dir'  => 'D:/someone-elses-box/backups',
                'temp_dir'       => 'D:/someone-elses-box/temp',
                'transcode_dir'  => 'D:/someone-elses-box/transcode',
                'skip_hidden'    => true,
            ],
        ], JSON_THROW_ON_ERROR));
        $configPath = $this->tempDir . '/config.json';

        $result = $this->loader->load($configPath, $templatePath);

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $globalConfig = $result->getValue()['global_config'];
        self::assertIsArray($globalConfig);

        self::assertArrayNotHasKey('data_dir', $globalConfig, 'data_dir must not travel with a seed');
        foreach (['log_dir', 'db_dir', 'db_backup_dir', 'temp_dir', 'transcode_dir'] as $key) {
            self::assertSame('', $globalConfig[$key], "{$key} must be blanked, not carried over");
        }
        self::assertTrue($globalConfig['skip_hidden'], 'a non-directory setting is left alone');
    }

    public function testASeedResetsCustomPlacementAndKeepsReadableUtf8AndLfFormatting(): void
    {
        $seed = $this->writeFile('seed.json', '{"global_config":{"temp_placement":"custom","temp_dir":"/old","label":"café / media"}}');
        $path = $this->tempDir . '/seeded/config.json';

        $result = $this->loader->load($path, $seed);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'global_config' => ['temp_placement' => 'beside', 'temp_dir' => '', 'label' => 'café / media'],
        ], $result->getValue());
        self::assertSame(
            "{\n    \"global_config\": {\n        \"temp_placement\": \"beside\",\n        \"temp_dir\": \"\",\n        \"label\": \"café / media\"\n    }\n}\n",
            file_get_contents($path),
        );
    }

    public function testASeedWithAByteOrderMarkIsStillStrippedOfItsPinnedDirectories(): void
    {
        $seed = $this->writeFile('bom-seed.json', "\xEF\xBB\xBF" . '{"global_config":{"db_dir":"D:/elsewhere","skip_hidden":true}}');
        $path = $this->tempDir . '/bom-seeded/config.json';

        $result = $this->loader->load($path, $seed);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['global_config' => ['db_dir' => '', 'skip_hidden' => true]], $result->getValue());
        self::assertStringStartsWith('{', (string) file_get_contents($path));
    }

    public function testAFileBlockingTheDataRootReturnsAFileSystemFailure(): void
    {
        $blocker = $this->writeFile('blocked', 'keep');
        $seed = $this->writeFile('seed.json', '{"global_config":{}}');

        $result = $this->loader->load($blocker . '/config.json', $seed);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('keep', file_get_contents($blocker));
        self::assertStringContainsString('Failed to create config folder', $result->getMessage());
    }

}
