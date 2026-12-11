<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Utils\PathNormalizer;
use App\Kernel\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A config.json the start refuses names its reason on every start that tries it.
 *
 * The web asks once for the startup banner and again for each request, so a second try on the
 * same Bootstrap must refuse for the same reason rather than run on a container left half built.
 *
 * Mirrors: src/Kernel/Bootstrap.php, src/Config/Loading/ConfigNormalizer.php.
 */
final class BootstrapInvalidConfigTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;
    private string $mediaPath;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('invalid-config');
        foreach (['log', 'db', 'trash', 'temp', 'data', 'media'] as $sub) {
            mkdir($root . '/' . $sub, 0777, true);
        }
        $template = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertTrue($template->isSuccess(), $template->getMessage());
        $document = $template->getValue();
        /** @var array<string, mixed> $global */
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $global['log_dir'] = $root . '/log';
        $global['db_dir'] = $root . '/db';
        $global['trash_dir'] = $root . '/trash';
        $global['temp_dir'] = $root . '/temp';
        $global['transcode_dir'] = $root . '/temp';
        $document['global_config'] = $global;
        $this->mediaPath = $root . '/media';
        $document['libraries'] = [['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => $this->mediaPath, 'media_type' => 'Blu-ray']]]];
        $document['connections'] = [];
        $this->configPath = $root . '/config.json';
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT));

        putenv('TABULARR_DB_PATH=' . $root . '/db/tabularr.db');
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testAnInvalidMediaTypeNamesTheSettingTheValueAndWhatItMayBeOnEveryTry(): void
    {
        $bootstrap = new Bootstrap();

        foreach (['the startup banner', 'the first request'] as $try) {
            try {
                $bootstrap->initialize(['silent' => true], $this->configPath);
                self::fail("The start went on for {$try}.");
                // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
            } catch (\RuntimeException $refusal) {
                self::assertSame(
                    'A path of library movies has media_type "Blu-ray" in config.json, which may be movie, series, music, or unknown: '
                    . PathNormalizer::forDisplay($this->mediaPath),
                    $refusal->getMessage(),
                    $try,
                );
            }
        }
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): string, string}> */
    public static function refusedDocuments(): iterable
    {
        yield 'a file that is not JSON' => [
            static fn(array $document): string => '{"global_config": ',
            'Tabularr cannot read its settings file',
        ];
        yield 'a library path with a NUL byte' => [
            static fn(array $document): string => (string) json_encode(['libraries' => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => "/media/Movies\0", 'media_type' => 'movie']]],
            ]] + $document),
            'the setting `libraries[0][paths][0][path]` holds a NUL byte',
        ];
        yield 'a connection without an id' => [
            static fn(array $document): string => (string) json_encode(['connections' => [['name' => 'Sonarr']]] + $document),
            'Each connection must have an ID.',
        ];
        yield 'two libraries with one id' => [
            static fn(array $document): string => (string) json_encode(['libraries' => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => []],
                ['id' => 'movies', 'name' => 'More Movies', 'paths' => []],
            ]] + $document),
            'Duplicate library id: movies',
        ];
    }

    /**
     * The settings file itself is refused before the container is kept, and its libraries
     * and connections after, and each kind gives its own reason on the second try as well.
     *
     * @param \Closure(array<string, mixed>): string $write
     */
    #[DataProvider('refusedDocuments')]
    public function testEveryKindOfRefusedSettingsFileGivesItsOwnReasonOnEveryTry(\Closure $write, string $reason): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($document);
        /** @var array<string, mixed> $document */
        file_put_contents($this->configPath, $write($document));
        $bootstrap = new Bootstrap();

        foreach (['the startup banner', 'the first request'] as $try) {
            try {
                $bootstrap->initialize(['silent' => true], $this->configPath);
                self::fail("The start went on for {$try}.");
                // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
            } catch (\RuntimeException $refusal) {
                self::assertStringContainsString($reason, $refusal->getMessage(), $try);
            }
        }
    }
}
