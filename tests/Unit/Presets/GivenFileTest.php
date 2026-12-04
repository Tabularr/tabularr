<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\Core\AppVersion;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Published;
use PresetSite\Drawer\DrawerFactory;
use PresetSite\Submissions\License;
use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the file the preset website gives: its preset's author and license are in it, in the shape the app
 * reads, and nothing else of it changes.
 */
final class GivenFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAPersonsFileNamesThemTheirLicenseAndItsVersion(): void
    {
        $file = GivenFile::of($this->preset(new Published('marlowe-example', License::By, 3)));

        self::assertSame(['id' => 'a1b2c3d4', 'author' => 'marlowe-example on GitHub', 'license' => 'CC BY 4.0', 'number' => 3, 'changed' => false], $this->source($file));
        self::assertSame(['id' => 'a1b2c3d4', 'author' => 'marlowe-example on GitHub', 'license' => 'CC0 1.0', 'number' => 1, 'changed' => false], $this->source(GivenFile::version($this->json(), 'a1b2c3d4', 'marlowe-example', License::Zero, 1)));
    }

    public function testAPresetWhoseAccountIsGoneNamesNobody(): void
    {
        self::assertSame('a former user', $this->source(GivenFile::of($this->preset(new Published('', License::By, 1))))['author']);
    }

    public function testTabularrsOwnNameTabularr(): void
    {
        $source = $this->source(GivenFile::of($this->preset(null)));

        self::assertSame(['id' => 'a1b2c3d4', 'author' => 'Tabularr', 'license' => 'AGPL-3.0-or-later', 'number' => 1, 'changed' => false], $source);
        self::assertSame(array_diff_key(PresetSource::included('a1b2c3d4')->forFile(), ['link' => true]), $source, 'The app and the website name Tabularr otherwise.');
        self::assertSame(AppVersion::NAME, GivenFile::OWN_AUTHOR);
    }

    public function testTheAppReadsItAndTakesNobodysWordForIt(): void
    {
        $data = json_decode(GivenFile::of($this->preset(new Published('marlowe-example', License::By, 3))), true);
        self::assertIsArray($data);
        $source = PresetSource::claimed($data[PresetSource::KEY] ?? null);

        self::assertSame(GivenFile::KEY, PresetSource::KEY);
        self::assertSame($data['source'], array_diff_key($source?->forFile() ?? [], ['link' => true]), 'The app adds the link to the page of the preset, which it builds of the id.');
        self::assertSame(PresetOrigin::File, $source?->origin);
    }

    public function testNothingElseOfTheFileChanges(): void
    {
        $given = json_decode(GivenFile::of($this->preset(null)));
        $kept = json_decode($this->json());
        self::assertIsObject($given);
        self::assertIsObject($kept);
        unset($given->source);

        self::assertEquals($kept, $given);
        self::assertStringContainsString('"empty": {}', GivenFile::of($this->preset(null)), 'An object that is empty became a list.');
        self::assertStringContainsString('"half": 1.0', GivenFile::of($this->preset(null)));
        self::assertStringContainsString('"name": "Ünï/“x”"', GivenFile::of($this->preset(null)));
    }

    public function testAFileThatWasSentWithASourceIsKeptWithoutItAndSaysWhoseItSaidItIs(): void
    {
        $tree = $this->createTemporaryDirectory('given');
        DrawingTree::write($tree);
        $drawer = DrawerFactory::create($tree . '/' . DrawerFactory::FOLDER);
        $sent = json_decode(SamplePresets::filter(), true);
        self::assertIsArray($sent);
        $draw = static fn(mixed $source): array => $drawer->draw(json_encode([...$sent, 'source' => $source], JSON_THROW_ON_ERROR))['preset'] ?? self::fail('The file was refused.');

        $drawn = $draw(['author' => "mar\u{202E}lowe<b>", 'license' => 'CC BY 4.0', 'origin' => 'online']);
        self::assertSame(['marlowe<b>', 'CC BY 4.0'], [$drawn['facts']['said_by'], $drawn['facts']['said_license']]);
        self::assertStringNotContainsString('marlowe', $drawn['json']);
        foreach ([null, 'x', [], ['author' => ''], ['author' => 7]] as $none) {
            $drawn = $draw($none);
            self::assertSame('', $drawn['facts']['said_by']);
        }
        unset($drawer);
        gc_collect_cycles();
    }

    private function json(): string
    {
        return "{\n    \"version\": 1,\n    \"name\": \"Ünï/“x”\",\n    \"config\": [\n        {\n            \"empty\": {},\n            \"half\": 1.0,\n            \"list\": []\n        }\n    ]\n}\n";
    }

    private function preset(?Published $published): Preset
    {
        return Preset::fromArray([
            'id' => 'a1b2c3d4', 'slug' => 'x', 'kind' => 'filter', 'name' => 'X', 'category' => 'Video', 'description' => '', 'file' => 'x.json', 'json' => $this->json(),
            'made_with' => '', 'search' => '', 'matches' => null, 'marks' => 0, 'rules' => [], 'columns' => [], 'empty' => [],
        ], $published);
    }

    /** @return array<array-key, mixed> */
    private function source(string $file): array
    {
        $data = json_decode($file, true);
        self::assertIsArray($data);
        self::assertIsArray($data['source']);

        return $data['source'];
    }
}
