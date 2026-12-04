<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Http\Request;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Security\PresetSourceSeal;
use App\Web\Services\IncludedPresets;
use PHPUnit\Framework\Attributes\DataProvider;
use PresetSite\Catalog\GivenFile;
use PresetSite\Submissions\License;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A preset's author and license through a download, an import, an edit, an export, and a settings file.
 */
final class PresetSourceTravelsTest extends ControllerDatabaseTest
{
    private const string ID = 'a1b2c3d4';

    private const array SOURCE = ['id' => self::ID, 'author' => 'marlowe-example on GitHub', 'license' => 'CC BY 4.0', 'number' => 2, 'changed' => false];

    private const array NO_WORDS = ['description' => '', 'category' => '', 'words' => ''];

    /** What is kept of a source, but who said it. */
    private const array STORED = self::SOURCE + self::NO_WORDS;

    /** What a file holds as its source. */
    private const array FILED = self::SOURCE + ['link' => 'https://presets.tabularr.com/p/' . self::ID];

    /** @return iterable<string, array{string, string}> */
    public static function kinds(): iterable
    {
        yield 'columns' => ['column', SamplePresets::column()];
        yield 'a filter' => ['filter', SamplePresets::filter()];
        yield 'a style' => ['style', SamplePresets::style()];
    }

    #[DataProvider('kinds')]
    public function testARoundTripKeepsTheAuthorAndSaysItWasChanged(string $kind, string $sample): void
    {
        // Downloaded from the website, and imported.
        $checked = $this->checked($kind, GivenFile::version($sample, self::ID, 'marlowe-example', License::By, 2));
        self::assertSame(self::STORED + ['origin' => 'file'], $checked['source']);
        $id = $this->saved($kind, $checked['config'], ['source_json' => (string) json_encode($checked['source'])]);
        self::assertSame(self::STORED + ['origin' => 'file'], $this->stored($id));

        // Exported as it is, and edited.
        self::assertSame(self::FILED, $this->exported($kind, $id)['source']);
        $edited = $this->edited($kind, $checked['config']);
        self::assertSame($id, $this->saved($kind, $edited, ['preset_id' => $id, 'name' => 'Mine Now']));
        self::assertSame([...self::STORED, 'changed' => true, 'origin' => 'file'], $this->stored($id));
        $file = $this->exported($kind, $id);
        self::assertSame([...self::FILED, 'changed' => true], $file['source']);

        // And imported again, somewhere else.
        $again = $this->checked($kind, (string) json_encode($file));
        self::assertSame([...self::STORED, 'changed' => true, 'origin' => 'file'], $again['source']);
        self::assertSame([...self::STORED, 'changed' => true, 'origin' => 'file'], $this->stored($this->saved($kind, $again['config'], ['source_json' => (string) json_encode($again['source'])])));
    }

    #[DataProvider('kinds')]
    public function testAnEditBeforeTheFirstSaveIsSaid(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $fields = ['source_json' => (string) json_encode(self::SOURCE), 'source_config' => (string) json_encode($config)];
        $isChanged = fn(array $saved, string $read): mixed => ($this->stored($this->saved($kind, $saved, ['source_config' => $read] + $fields)) ?? [])['changed'];

        self::assertFalse($isChanged($config, $fields['source_config']));
        self::assertTrue($isChanged($this->edited($kind, $config), $fields['source_config']));
        foreach (['', 'null', '7', '[['] as $none) {
            self::assertFalse($isChanged($config, $none));
        }
    }

    #[DataProvider('kinds')]
    public function testOnlyOnlineLooksLikeOnline(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $source = PresetSource::claimed(self::SOURCE) ?? self::fail('No source.');
        ['source_fingerprint' => $print, 'source_seal' => $seal] = $sealed = $this->sealed($source, $config);

        self::assertSame('online', $this->savedOrigin($kind, $config, $sealed));
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_fingerprint' => PresetSource::fingerprint($this->edited($kind, $config))] + $sealed), 'A seal holds for another config.');
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_fingerprint' => ''] + $sealed));
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_json' => (string) json_encode(self::SOURCE)] + $this->sealed($source->changed(), $config)), 'One that lost a part can say that it did not.');
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_json' => (string) json_encode(self::SOURCE + ['origin' => 'online', 'seal' => $seal]), 'source_fingerprint' => $print]));
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_seal' => str_repeat('0', 64)] + $sealed));
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_json' => (string) json_encode(['author' => 'another'] + self::SOURCE)] + $sealed), 'A seal holds for another author.');
        self::assertSame('file', $this->savedOrigin($kind, $config, ['source_json' => (string) json_encode(['author' => 'Tabularr', 'license' => PresetSource::INCLUDED_LICENSE, 'origin' => 'included'] + self::SOURCE)]));

        // A file that holds a seal and a mark of its own is a file all the same.
        $file = (string) json_encode([...(array) json_decode($sample, true), 'source' => self::SOURCE + ['origin' => 'online', 'seal' => $seal], 'source_seal' => $seal, 'source_fingerprint' => $print, 'origin' => 'online']);
        self::assertSame('file', $this->saidBy($kind, $file)['origin']);
    }

    /** A seal says that the website had this preset, so one that holds something else is said to be changed. */
    #[DataProvider('kinds')]
    public function testASealWithAnotherConfigSaysThatItWasChanged(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $sealed = $this->sealed(PresetSource::claimed(self::SOURCE) ?? self::fail('No source.'), $config);

        self::assertSame(self::STORED + ['origin' => 'online'], $this->stored($this->saved($kind, $config, $sealed)));
        $another = $this->edited($kind, $config);
        self::assertSame([...self::STORED, 'changed' => true, 'origin' => 'online'], $this->stored($this->saved($kind, $another, $sealed + ['source_config' => (string) json_encode($another)])));
    }

    #[DataProvider('kinds')]
    public function testOneFromOnlineKeepsItsMarkThroughAnEditAndACopy(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $source = PresetSource::claimed(self::SOURCE) ?? self::fail('No source.');
        $id = $this->saved($kind, $config, $this->sealed($source, $config));

        self::assertSame($id, $this->saved($kind, $config, ['preset_id' => $id, 'name' => 'Another Name', 'source_json' => (string) json_encode(['author' => 'nobody'] + self::SOURCE)]));
        self::assertSame(self::STORED + ['origin' => 'online'], $this->stored($id), 'A save took another source.');
        $copy = $this->saved($kind, $this->edited($kind, $config), ['source_of' => $id]);
        self::assertSame([...self::STORED, 'changed' => true, 'origin' => 'online'], $this->stored($copy));
        self::assertSame(self::STORED + ['origin' => 'online'], $this->stored($this->saved($kind, $config, ['source_of' => $id])));
        self::assertSame(self::FILED, $this->exported($kind, $id)['source'], 'A file says who checked it.');

        $repository = $this->service(UiPresetRepository::class);
        $duplicated = match ($kind) {
            'column' => $repository->duplicateColumnPreset($copy),
            'filter' => $repository->duplicateFilterPreset($copy),
            default  => $repository->duplicateStylePreset($copy),
        };
        self::assertTrue($duplicated->isSuccess());
        self::assertSame($this->stored($copy), $this->stored(Cast::toString($duplicated->getValue()['saved_preset_id'] ?? '')));
    }

    #[DataProvider('kinds')]
    public function testAPresetMadeHereNamesNobody(string $kind, string $sample): void
    {
        $checked = $this->checked($kind, $sample);
        self::assertNull($checked['source']);
        $id = $this->saved($kind, $checked['config']);

        self::assertNull($this->stored($id));
        self::assertArrayNotHasKey('source', $this->exported($kind, $id));
        $this->saved($kind, $this->edited($kind, $checked['config']), ['preset_id' => $id]);
        self::assertNull($this->stored($id));
    }

    public function testAStyleThatIsNotSavedIsExportedWithWhereItCameFrom(): void
    {
        $checked = $this->checked('style', SamplePresets::style());
        $source = (string) json_encode(self::SOURCE + ['origin' => 'file']);

        self::assertSame(self::FILED, $this->exportedDraft($checked['config'], ['source_json' => $source]));
        self::assertNull($this->exportedDraft($checked['config'], []));
        $id = $this->saved('style', $checked['config'], ['source_json' => $source]);
        self::assertSame(self::FILED, $this->exportedDraft($checked['config'], ['preset_id' => $id]));
        self::assertSame([...self::FILED, 'changed' => true], $this->exportedDraft($this->edited('style', $checked['config']), ['preset_id' => $id]), 'An edit that is not saved is not said.');
        self::assertSame('Tabularr', ((array) $this->exportedDraft($this->template('style', 'hdr-colors'), []))['author']);
        self::assertSame([IncludedPresets::id('style', 'hdr-colors'), true], [((array) $this->exportedDraft($checked['config'], ['template_id' => 'hdr-colors']))['id'], ((array) $this->exportedDraft($checked['config'], ['template_id' => 'hdr-colors']))['changed']]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function templates(): iterable
    {
        yield 'columns' => ['column', 'quality-review'];
        yield 'a filter' => ['filter', 'lossy-audio-on-remux'];
        yield 'a style' => ['style', 'tabularr-default'];
    }

    #[DataProvider('templates')]
    public function testOneThatComesWithTheAppIsTabularrs(string $kind, string $template): void
    {
        $config = $this->template($kind, $template);
        $source = ['id' => IncludedPresets::id($kind, $template), 'author' => 'Tabularr', 'license' => 'AGPL-3.0-or-later', 'number' => 1, 'changed' => false];
        $link = ['link' => 'https://presets.tabularr.com/p/' . $source['id']];
        $website = json_decode(GivenFile::of(\PresetSite\Catalog\Preset::fromArray(['id' => $source['id'], 'slug' => 'x', 'kind' => $kind, 'name' => 'X', 'category' => '', 'description' => '', 'file' => 'x', 'json' => '{"name":"X"}', 'made_with' => '', 'search' => '', 'matches' => null, 'marks' => 0, 'rules' => [], 'columns' => [], 'empty' => []])), true);

        // Imported from Templates, and one that was there before sources were kept.
        $imported = $this->saved($kind, $config, ['template_id' => $template]);
        $before = $this->saved($kind, $config);
        self::assertNull($this->stored($before), 'Something filled the source in.');
        foreach ([$imported, $before] as $id) {
            self::assertSame($source + $link, $this->exported($kind, $id)['source']);
            self::assertSame($source, is_array($website) ? $website['source'] : null);
        }

        // Once it differs, it says so, and goes on saying so.
        foreach ([$imported, $before] as $id) {
            $this->saved($kind, $this->edited($kind, $config), ['preset_id' => $id]);
            self::assertSame([...$source, 'changed' => true, ...$link], $this->exported($kind, $id)['source']);
            $this->saved($kind, $config, ['preset_id' => $id]);
            self::assertSame([...$source, 'changed' => true, ...$link], $this->exported($kind, $id)['source'], 'A change that was undone is no change.');
        }

        // One that was customized before its first save differs from the start.
        self::assertSame([...$source, 'changed' => true, ...self::NO_WORDS, 'origin' => 'included'], $this->stored($this->saved($kind, $this->edited($kind, $config), ['template_id' => $template])));
        self::assertNull($this->stored($this->saved($kind, $this->edited($kind, $config), ['template_id' => 'no-such-template'])));

        // And nobody takes the name.
        $file = $this->exported($kind, $imported);
        self::assertSame('file', $this->saidBy($kind, (string) json_encode($file))['origin']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'a text' => ['marlowe'];
        yield 'a number' => [7];
        yield 'null' => [null];
        yield 'a list' => [[self::SOURCE]];
        yield 'no author' => [['author' => ''] + self::SOURCE];
        yield 'an author of another type' => [['author' => ['x' => 'y']] + self::SOURCE];
        yield 'deep nesting' => [['author' => array_reduce(range(1, 200), static fn(mixed $in): array => [$in], 'x')]];
    }

    #[DataProvider('unreadable')]
    public function testAFileWhoseSourceCannotBeReadImportsAsToday(mixed $source): void
    {
        $plain = $this->checked('filter', SamplePresets::filter());
        $checked = $this->checked('filter', (string) json_encode([...(array) json_decode(SamplePresets::filter(), true), 'source' => $source]));

        self::assertNull($checked['source']);
        self::assertSame([$plain['name'], $plain['notes']], [$checked['name'], $checked['notes']]);
    }

    public function testAForgedOrOversizedSourceIsCut(): void
    {
        $source = $this->saidBy('filter', (string) json_encode([...(array) json_decode(SamplePresets::filter(), true), 'source' => ['id' => 'javascript:alert(1)', 'author' => "x\u{202E}" . str_repeat('y', 50_000), 'license' => '<b>' . str_repeat('z', 900), 'number' => '9', 'changed' => 1]]));

        self::assertSame(['', 1, false, 'file'], [$source['id'], $source['number'], $source['changed'], $source['origin']]);
        self::assertLessThanOrEqual(60, mb_strlen(Cast::toString($source['author'])));
        self::assertLessThanOrEqual(40, mb_strlen(Cast::toString($source['license'])));
        self::assertSame('file', $this->stored($this->saved('filter', $this->checked('filter', SamplePresets::filter())['config'], ['source_json' => str_repeat(' ', 10_000) . '{"author":"x"}']))['origin'] ?? 'file');
    }

    /** Export gives back what came in: the words beside the source, in the order a reader meets them. */
    #[DataProvider('kinds')]
    public function testThePresetsWordsGoThroughAnImportAnEditAndAnExport(string $kind, string $sample): void
    {
        $words = ['description' => 'It finds the old codecs.', 'category' => 'Video', 'words' => 'codec, 4k'];
        $file = (string) json_encode([...(array) json_decode(GivenFile::version($sample, self::ID, 'marlowe-example', License::By, 2), true), ...$words]);
        $checked = $this->checked($kind, $file);
        self::assertSame([...self::SOURCE, ...$words, 'origin' => 'file'], $checked['source']);
        $id = $this->saved($kind, $checked['config'], ['source_json' => (string) json_encode($checked['source'])]);

        $exported = $this->exported($kind, $id);
        self::assertSame(['version', 'made_with', 'preset_type', 'name', 'description', 'category', 'words', 'source', 'config'], array_keys($exported));
        self::assertSame($words, array_intersect_key($exported, $words));
        $this->saved($kind, $this->edited($kind, $checked['config']), ['preset_id' => $id]);
        self::assertSame($words, array_intersect_key($this->exported($kind, $id), $words), 'An edit lost the words.');
        self::assertSame([...self::SOURCE, 'changed' => true, ...$words, 'origin' => 'file'], $this->checked($kind, (string) json_encode($this->exported($kind, $id)))['source']);

        // A settings file keeps them, and a source without words is a file's without them.
        $exportedRows = $this->service(UiPresetRepository::class)->exportUserPresets()->getValue();
        self::assertSame($words, array_values(array_filter(array_map(static fn($preset): array => $preset->source?->wordsForFile() ?? [], $exportedRows)))[0] ?? []);
        self::assertArrayNotHasKey('description', $this->exported($kind, $this->saved($kind, $checked['config'], ['source_json' => (string) json_encode(self::SOURCE)])));
    }

    /** Update takes the newer version whole: its config, and the website's word for it under this server's seal. */
    #[DataProvider('kinds')]
    public function testUpdateTakesTheNewerVersionAndItsSource(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $source = PresetSource::claimed(self::SOURCE) ?? self::fail('No source.');
        $id = $this->saved($kind, $config, $this->sealed($source, $config));
        $this->saved($kind, $this->edited($kind, $config), ['preset_id' => $id]);
        self::assertTrue(($this->stored($id) ?? [])['changed'] ?? null, 'The edit was not said.');

        // A review sends the config as the reader took it.
        $newer = $this->checked($kind, (string) json_encode(['config' => $this->edited($kind, $config)] + (array) json_decode($sample, true)))['config'];
        $three = PresetSource::claimed(['number' => 3, 'description' => 'Version three.'] + self::SOURCE) ?? self::fail('No source.');
        self::assertSame($id, $this->saved($kind, $newer, ['preset_id' => $id, 'source_update' => '1'] + $this->sealed($three, $newer)));
        self::assertSame([...self::STORED, 'number' => 3, 'description' => 'Version three.', 'origin' => 'online'], $this->stored($id));

        // A source this server did not seal, or of another preset, updates nothing.
        $four = PresetSource::claimed(['number' => 4] + self::SOURCE) ?? self::fail('No source.');
        $this->saved($kind, $newer, ['preset_id' => $id, 'source_update' => '1', 'source_json' => $four->json()]);
        $other = PresetSource::claimed(['id' => 'ffffffff', 'number' => 9] + self::SOURCE) ?? self::fail('No source.');
        $this->saved($kind, $newer, ['preset_id' => $id, 'source_update' => '1'] + $this->sealed($other, $newer));
        self::assertSame([...self::STORED, 'number' => 3, 'description' => 'Version three.', 'origin' => 'online'], $this->stored($id), 'Another source took the place of the sealed one.');
    }

    /** A file opens the same review as Online: what it does in words, and the kind it holds. */
    #[DataProvider('kinds')]
    public function testAFileIsCheckedForTheReview(string $kind, string $sample): void
    {
        $checked = $this->checked($kind, $sample);

        self::assertSame($kind, $checked['kind']);
        self::assertNotSame('', $checked['words']['lead']);
        self::assertNotSame([], $checked['words']['lines']);
        self::assertSame(PresetSource::fingerprint($checked['config']), $checked['fingerprint']);
    }

    public function testAnImportThatLosesAPartIsChanged(): void
    {
        $file = (string) json_encode([...(array) json_decode(SamplePresets::file('column', 'Wide', [['key' => 'file.filename', 'enabled' => true], ['key' => 'title.from_later', 'enabled' => true]]), true), 'source' => self::SOURCE]);

        self::assertTrue($this->saidBy('column', $file)['changed']);
    }

    public function testASettingsFileCarriesTheSourceAndAnOlderOrLaterOneImportsAsBefore(): void
    {
        $repository = $this->service(UiPresetRepository::class);
        $row = ['type' => 'filter', 'name' => 'Only Remuxes', 'config' => ['rules' => [['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => ['x']]], 'additional_files' => '']];
        $stored = fn(): mixed => $this->db->querySingle("SELECT source_json FROM ui_presets WHERE name = 'Only Remuxes'");
        $import = static function (array $row) use ($repository): array {
            $skipped = [];
            $imported = $repository->importUserPresets([$row], $skipped);

            return [$imported->isSuccess() ? $imported->getValue() : -1, $skipped];
        };
        $kept = json_encode(self::STORED + ['origin' => 'file']);

        // It carries the source, and what it says of who checked it counts for nothing.
        self::assertSame([1, []], $import([...$row, 'source' => self::SOURCE + ['origin' => 'online', 'seal' => 'x']]));
        self::assertSame($kept, $stored());
        $exported = $repository->exportUserPresets()->getValue();
        self::assertSame(self::FILED, $exported[0]->source?->forFile());

        // A file from before holds none, and another preset of the name is not this one.
        self::assertSame([1, []], $import($row));
        self::assertSame('', $stored());

        // A later version's holds more, or is of another kind.
        self::assertSame([1, []], $import([...$row, 'source' => self::SOURCE + ['host' => 'elsewhere', 'more' => ['x']]]));
        self::assertSame($kept, $stored());
        foreach (['text', 7, null, [], ['id' => self::ID], [self::SOURCE], ['author' => ['of another shape']]] as $later) {
            self::assertSame([1, []], $import([...$row, 'source' => $later, 'later_key' => ['x']]));
            self::assertSame('', $stored());
        }
    }

    /**
     * What a preview of Online hands out of a source.
     *
     * @param array<array-key, mixed> $config
     * @return array{source_json: string, source_fingerprint: string, source_seal: string}
     */
    private function sealed(PresetSource $source, array $config): array
    {
        $print = PresetSource::fingerprint($config);

        return ['source_json' => $source->json(), 'source_fingerprint' => $print, 'source_seal' => $this->service(PresetSourceSeal::class)->seal($source, $print)];
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<string, string> $fields
     */
    private function savedOrigin(string $kind, array $config, array $fields): string
    {
        return Cast::toString($this->stored($this->saved($kind, $config, $fields))['origin'] ?? '');
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<string, string> $fields
     */
    private function exportedDraft(array $config, array $fields): mixed
    {
        $response = $this->service(MediaTablePresetController::class)->exportStylePreset($this->post($fields + ['name' => 'A Draft', 'config_json' => (string) json_encode($config)]));

        return $this->responseValue($response, 'data.source');
    }

    /** @return array<string, mixed> */
    private function saidBy(string $kind, string $file): array
    {
        return $this->checked($kind, $file)['source'] ?? self::fail('The file names nobody.');
    }

    /** @return array{name: string, config: array<array-key, mixed>, notes: list<string>, source: array<string, mixed>|null, kind: string, fingerprint: string, words: array{lead: string, lines: list<array{text: string, join: string}>}} */
    private function checked(string $kind, string $file): array
    {
        $response = $this->service(MediaTablePresetController::class)->checkImportedPreset($this->post(['type' => $kind, 'file' => $file]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var array{name: string, config: array<array-key, mixed>, notes: list<string>, source: array<string, mixed>|null, kind: string, fingerprint: string, words: array{lead: string, lines: list<array{text: string, join: string}>}} */
        return $this->responseValue($response, 'data');
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<string, string> $fields
     */
    private function saved(string $kind, array $config, array $fields = []): string
    {
        $controller = $this->service(MediaTablePresetController::class);
        $body = match ($kind) {
            'column' => ['columns_json' => (string) json_encode($config)],
            'filter' => ['rules_json' => (string) json_encode($config['rules'] ?? []), 'additional_files' => Cast::toString($config['additional_files'] ?? '')],
            default  => ['config_json' => (string) json_encode($config)],
        };
        $request = $this->post($fields + $body + ['name' => 'A Preset', 'preset_id' => '']);
        $response = match ($kind) {
            'column' => $controller->saveColumnPreset($request),
            'filter' => $controller->saveFilterPreset($request),
            default  => $controller->saveStylePreset($request),
        };
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return Cast::toString($this->responseValue($response, 'data.saved_preset_id'));
    }

    /** @return array<string, mixed> */
    private function exported(string $kind, string $id): array
    {
        $controller = $this->service(MediaTablePresetController::class);
        $response = match ($kind) {
            'column' => $controller->exportColumnPreset($this->post(['preset_id' => $id])),
            'filter' => $controller->exportFilterPreset($this->post(['preset_id' => $id])),
            default  => $controller->exportStylePreset($this->post(['preset_id' => $id, 'name' => 'A Preset', 'config_json' => Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . (int) $id))])),
        };
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var array<string, mixed> */
        return $this->responseValue($response, 'data');
    }

    /** @return array<string, mixed>|null */
    private function stored(string $id): ?array
    {
        $json = Cast::toString($this->db->querySingle('SELECT source_json FROM ui_presets WHERE id = ' . (int) $id));

        /** @var array<string, mixed>|null */
        return $json === '' ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private function edited(string $kind, array $config): array
    {
        if ($kind === 'column') {
            return array_slice($config, 0, -1);
        }
        $key = $kind === 'filter' ? 'rules' : 'styles';
        $rows = (array) $config[$key];
        $rows[] = $kind === 'filter'
            ? ['source' => 'release', 'field' => 'quality_name', 'operator' => 'contains', 'values' => ['edited']]
            : ['columns' => [['source' => 'release', 'field' => 'quality_name']], 'operator' => 'contains', 'values' => ['edited'], 'when' => [], 'decoration' => ['textColor' => 'style-red']];

        return [...$config, $key => $rows];
    }

    /** @return array<array-key, mixed> */
    private function template(string $kind, string $id): array
    {
        $templates = $this->service(PresetTemplateRepository::class)->listTemplates($kind)->getValue();
        $template = array_find($templates, static fn(array $template): bool => $template['id'] === $id);

        return $template['config'] ?? self::fail("{$id} does not ship.");
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/media/presets', [], [], $body, ['Accept' => 'application/json']);
    }
}
