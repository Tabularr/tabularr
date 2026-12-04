<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\PresetTemplateRepository;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class PresetTemplateRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Config&Stub $config;
    private LoggerInterface&Stub $logger;
    private PresetTemplateRepository $repository;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->repository = new PresetTemplateRepository($this->config, $this->logger);

        // Create a unique temp directory for each test.
        $this->tempDir = $this->createTemporaryDirectory('preset_template_test') . '/preset_template_test';
    }

    protected function tearDown(): void
    {
        // Clean up temp directory recursively.
    }

    // Helpers

    /** @param array<string, mixed> $data */
    private function createTemplateFile(string $type, string $filename, array $data): string
    {
        $data += ['category' => 'Library', 'description' => 'Shows library metadata.', 'keywords' => ['browse']];
        $dir = $this->tempDir . '/web/assets/templates/' . $type;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . '/' . $filename;
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES));
        return $path;
    }

    /**
     * Write a fixture whose *content* is the point. Malformed JSON, missing keys.
     * into the same directory {@see createTemplateFile()} uses.
     *
     * It exists because the alternative (spelling the path out at the call site) had
     * already drifted: the two malformed fixtures below were being written to
     * `web/assets/presets/<type>`, a directory the repository never reads and that
     * nothing had created, so both writes failed with a warning and the test asserted
     * that a directory holding one good file yielded one template. True, and no
     * evidence at all that a malformed file gets skipped.
     */
    private function createRawTemplateFile(string $type, string $filename, string $contents): string
    {
        $dir = $this->tempDir . '/web/assets/templates/' . $type;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . '/' . $filename;
        file_put_contents($path, $contents);
        return $path;
    }

    private function mockAppDir(): void
    {
        $this->config->method('getAppDir')->willReturn($this->tempDir);
    }

    // listTemplates(). Invalid type

    public function testListTemplatesRejectsInvalidType(): void
    {
        $result = $this->repository->listTemplates('invalid');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Invalid template type', $result->getMessage());
    }

    public function testListTemplatesReadsTheTrackTemplates(): void
    {
        $this->mockAppDir();
        $this->createTemplateFile('tracks', 'a.json', ['version' => 1, 'preset_type' => 'tracks', 'name' => 'A', 'config' => ['version' => 2]]);

        $result = $this->repository->listTemplates('tracks');

        self::assertTrue($result->isSuccess());
        self::assertSame([['a', 'tracks']], array_map(static fn(array $template): array => [$template['id'], $template['preset_type']], $result->getValue()));
    }

    // listTemplates(). Empty / missing directory

    public function testListTemplatesReturnsEmptyForMissingDirectory(): void
    {
        $this->mockAppDir();

        $result = $this->repository->listTemplates('column');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testListTemplatesReturnsEmptyForEmptyDirectory(): void
    {
        $dir = $this->tempDir . '/web/assets/templates/column';
        mkdir($dir, 0777, true);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('column');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    // listTemplates(). Valid templates

    public function testListTemplatesReturnsValidTemplates(): void
    {
        $this->createTemplateFile('column', 'movie-browser.json', [
            'version'     => 1,
            'preset_type' => 'column',
            'name'        => 'Movie Browser',
            'config'      => [['key' => 'file.filename']],
        ]);
        $this->createTemplateFile('column', 'tv-browser.json', [
            'version'     => 1,
            'preset_type' => 'column',
            'name'        => 'TV Browser',
            'config'      => [['key' => 'title.title']],
        ]);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('column');

        self::assertTrue($result->isSuccess());
        $templates = $result->getValue();
        self::assertCount(2, $templates);

        // Sorted alphabetically by name.
        self::assertSame('Movie Browser', $templates[0]['name']);
        self::assertSame('TV Browser', $templates[1]['name']);

        // IDs derived from filename.
        self::assertSame('movie-browser', $templates[0]['id']);
        self::assertSame('tv-browser', $templates[1]['id']);

        // Config is included.
        self::assertSame([['key' => 'file.filename']], $templates[0]['config']);
    }

    public function testListTemplatesIncludesSearchMetadata(): void
    {
        $this->createTemplateFile('filter', 'vision.json', [
            'preset_type' => 'filter',
            'name' => 'Dolby Vision',
            'category' => ' Video ',
            'description' => ' Finds Dolby Vision metadata. ',
            'keywords' => [' DV ', 'HDR'],
            'config' => [],
        ]);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('filter');

        self::assertTrue($result->isSuccess());
        $template = $result->getValue()[0];
        self::assertSame('Video', $template['category']);
        self::assertSame('Finds Dolby Vision metadata.', $template['description']);
        self::assertSame(['DV', 'HDR'], $template['keywords']);
    }

    public function testListTemplatesSkipsInvalidSearchMetadata(): void
    {
        $invalid = [
            ['category' => ' '],
            ['description' => ''],
            ['category' => 42],
            ['description' => ['not text']],
            ['keywords' => null],
            ['keywords' => 'DV'],
            ['keywords' => ['DV' => 'HDR']],
            ['keywords' => [42]],
            ['keywords' => [' ']],
        ];
        foreach ($invalid as $index => $metadata) {
            $this->createTemplateFile('filter', 'bad-' . $index . '.json', $metadata + [
                'preset_type' => 'filter', 'name' => 'Invalid', 'config' => [],
            ]);
        }
        $this->createTemplateFile('filter', 'valid.json', ['preset_type' => 'filter', 'name' => 'Valid', 'config' => []]);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('filter');

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue());
        self::assertSame('Valid', $result->getValue()[0]['name']);
    }

    // listTemplates(). Malformed files are silently skipped

    public function testListTemplatesSkipsMalformedFiles(): void
    {
        $this->createTemplateFile('filter', 'good.json', [
            'version'     => 1,
            'preset_type' => 'filter',
            'name'        => 'Good Filter',
            'config'      => [],
        ]);
        // File with invalid JSON.
        $bad = $this->createRawTemplateFile('filter', 'bad.json', 'this is not json');
        // File missing required keys.
        $incomplete = $this->createRawTemplateFile(
            'filter',
            'incomplete.json',
            (string) json_encode(['version' => 1]),
        );
        // The skip is only news if the files are actually there to be skipped.
        self::assertFileExists($bad);
        self::assertFileExists($incomplete);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('filter');

        self::assertTrue($result->isSuccess());
        $templates = $result->getValue();
        self::assertCount(1, $templates);
        self::assertSame('Good Filter', $templates[0]['name']);
    }

    // listTemplates(). All three valid types work

    public function testListTemplatesAcceptsAllValidTypes(): void
    {
        foreach (['column', 'filter', 'style'] as $type) {
            $this->createTemplateFile($type, 'test.json', [
                'version'     => 1,
                'preset_type' => $type,
                'name'        => 'Test ' . $type,
                'config'      => [],
            ]);
        }
        $this->mockAppDir();

        foreach (['column', 'filter', 'style'] as $type) {
            $result = $this->repository->listTemplates($type);
            self::assertTrue($result->isSuccess(), "Type '$type' should succeed");
            self::assertCount(1, $result->getValue(), "Type '$type' should have 1 template");
        }
    }

    // listTemplates(). Style config with nested styles

    public function testListTemplatesPreservesNestedStyleConfig(): void
    {
        $config = ['styles' => [['icon' => 'fa-star', 'color' => '#ff0']]];
        $this->createTemplateFile('style', 'fancy.json', [
            'version'     => 1,
            'preset_type' => 'style',
            'name'        => 'Fancy',
            'config'      => $config,
        ]);
        $this->mockAppDir();

        $result = $this->repository->listTemplates('style');

        self::assertTrue($result->isSuccess());
        $templates = $result->getValue();
        self::assertCount(1, $templates);
        self::assertSame($config, $templates[0]['config']);
    }

    /** Names use natural case-insensitive ordering rather than fixture filename order. */
    public function testTemplateNamesSortNaturallyAndBlankDescriptionsAreRejected(): void
    {
        foreach (['a.json' => 'Preset 10', 'b.json' => 'preset 2', 'c.json' => 'Preset 1'] as $file => $name) {
            $this->createTemplateFile('column', $file, ['preset_type' => 'column', 'name' => $name, 'config' => []]);
        }
        $this->createTemplateFile('column', 'd.json', ['preset_type' => 'column', 'name' => 'Blank', 'description' => '   ', 'config' => []]);
        $this->createRawTemplateFile('column', 'e.json', '{"category":"Library","description":"Valid description.","keywords":[],"preset_type":"column","name":"No config","config":42}');
        $this->mockAppDir();
        $result = $this->repository->listTemplates('column');
        self::assertTrue($result->isSuccess());
        self::assertSame(['No config', 'Preset 1', 'preset 2', 'Preset 10'], array_column($result->getValue(), 'name'));
        self::assertSame([], $result->getValue()[0]['config']);
    }

}
