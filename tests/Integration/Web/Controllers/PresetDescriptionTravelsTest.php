<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A column, filter, style, or rename preset's description, as the Tracks Preset Builder keeps one:
 * saved with the preset, listed with it for every preset menu, and carried through an edit, a
 * duplicate, an export, an import, and a settings file.
 */
final class PresetDescriptionTravelsTest extends ControllerDatabaseTest
{
    private const string WORDS = 'Shows the audio of every file.';

    /** @return iterable<string, array{string, string}> */
    public static function kinds(): iterable
    {
        yield 'columns' => ['column', SamplePresets::column()];
        yield 'a filter' => ['filter', SamplePresets::filter()];
        yield 'a style' => ['style', SamplePresets::style()];
    }

    #[DataProvider('kinds')]
    public function testASavedDescriptionIsListedAndStored(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $response = $this->save($kind, $config, ['description' => "  Shows the\u{200B} audio of every file. \n"]);
        $id = Cast::toString($this->responseValue($response, 'data.saved_preset_id'));

        self::assertSame(self::WORDS, $this->stored($id));
        self::assertSame(self::WORDS, $this->listed($response, $id)['description'] ?? null);
    }

    /** An edit that posts no Description field keeps the stored one, and an empty field clears it. */
    #[DataProvider('kinds')]
    public function testAnEditKeepsOrClearsIt(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $id = $this->saved($kind, $config, ['description' => self::WORDS]);

        $this->saved($kind, $config, ['preset_id' => $id, 'name' => 'Renamed']);
        self::assertSame(self::WORDS, $this->stored($id));
        $this->saved($kind, $config, ['preset_id' => $id, 'description' => 'Other words.']);
        self::assertSame('Other words.', $this->stored($id));
        $this->saved($kind, $config, ['preset_id' => $id, 'description' => '']);
        self::assertSame('', $this->stored($id));
    }

    #[DataProvider('kinds')]
    public function testADescriptionPastTheLimitIsRefusedAndNothingIsSaved(string $kind, string $sample): void
    {
        $config = $this->checked($kind, $sample)['config'];
        $id = $this->saved($kind, $config, ['description' => str_repeat('é', PresetLimits::DESCRIPTION_LENGTH)]);
        self::assertSame(PresetLimits::DESCRIPTION_LENGTH, mb_strlen($this->stored($id)));

        $response = $this->save($kind, $config, ['preset_id' => $id, 'description' => str_repeat('é', PresetLimits::DESCRIPTION_LENGTH + 1)]);
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('A preset description takes at most ' . PresetLimits::DESCRIPTION_LENGTH . ' characters.', $response->getBody());
        self::assertSame(PresetLimits::DESCRIPTION_LENGTH, mb_strlen($this->stored($id)));
    }

    #[DataProvider('kinds')]
    public function testADuplicateKeepsIt(string $kind, string $sample): void
    {
        $id = $this->saved($kind, $this->checked($kind, $sample)['config'], ['description' => self::WORDS]);
        $controller = $this->service(MediaTablePresetController::class);
        $response = match ($kind) {
            'column' => $controller->duplicateColumnPreset($this->post(['preset_id' => $id])),
            'filter' => $controller->duplicateFilterPreset($this->post(['preset_id' => $id])),
            default  => $controller->duplicateStylePreset($this->post(['preset_id' => $id])),
        };

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(self::WORDS, $this->stored(Cast::toString($this->responseValue($response, 'data.saved_preset_id'))));
    }

    /** Export writes it after the name, and Import reads it back for the review to save. */
    #[DataProvider('kinds')]
    public function testAFileCarriesIt(string $kind, string $sample): void
    {
        $id = $this->saved($kind, $this->checked($kind, $sample)['config'], ['description' => self::WORDS]);
        $file = $this->exported($kind, $id);

        self::assertSame(['version', 'made_with', 'preset_type', 'name', 'description', 'config'], array_keys($file));
        self::assertSame(self::WORDS, $file['description']);
        self::assertSame(self::WORDS, $this->checked($kind, (string) json_encode($file))['description']);
        self::assertSame('', $this->checked($kind, $sample)['description'], 'A file without one gives none.');
        self::assertArrayNotHasKey('description', $this->exported($kind, $this->saved($kind, $this->checked($kind, $sample)['config'])));
    }

    /** A preset's own description is the one its file holds, over the one its source came with. */
    public function testItsOwnDescriptionWinsOverTheSourcesInTheFile(): void
    {
        $file = (string) json_encode([...(array) json_decode(SamplePresets::filter(), true), 'description' => 'The words it came with.', 'source' => ['author' => 'someone', 'license' => 'CC BY 4.0']]);
        $checked = $this->checked('filter', $file);
        $id = $this->saved('filter', $checked['config'], ['source_json' => (string) json_encode($checked['source']), 'description' => self::WORDS]);

        self::assertSame(self::WORDS, $this->exported('filter', $id)['description']);
        $this->saved('filter', $checked['config'], ['preset_id' => $id, 'description' => '']);
        self::assertSame('The words it came with.', $this->exported('filter', $id)['description'], 'With none of its own, the file keeps what came in.');
    }

    public function testAStyleThatIsNotSavedIsExportedWithTheDescriptionInTheBuilder(): void
    {
        $config = $this->checked('style', SamplePresets::style())['config'];
        $response = $this->service(MediaTablePresetController::class)->exportStylePreset($this->post(['name' => 'A Draft', 'description' => self::WORDS, 'config_json' => (string) json_encode($config)]));

        self::assertSame(self::WORDS, $this->responseValue($response, 'data.description'));
    }

    /** A settings file carries it, a file from before has none and keeps the stored one, and a longer one is cut and said. */
    public function testASettingsFileCarriesIt(): void
    {
        $repository = $this->service(UiPresetRepository::class);
        $id = $this->saved('filter', $this->checked('filter', SamplePresets::filter())['config'], ['description' => self::WORDS, 'name' => 'Only Remuxes']);
        $exported = $repository->exportUserPresets()->getValue();
        self::assertSame(self::WORDS, $exported[0]->description);

        $row = ['type' => 'filter', 'name' => 'Only Remuxes', 'config' => $exported[0]->config];
        $skipped = [];
        self::assertSame(1, $repository->importUserPresets([$row], $skipped)->getValue());
        self::assertSame(self::WORDS, $this->stored($id), 'A row from before keeps the stored description.');
        self::assertSame(1, $repository->importUserPresets([[...$row, 'description' => 'From the file.']], $skipped)->getValue());
        self::assertSame('From the file.', $this->stored($id));
        self::assertSame([], $skipped);

        self::assertSame(1, $repository->importUserPresets([[...$row, 'description' => str_repeat('a', PresetLimits::DESCRIPTION_LENGTH + 5)]], $skipped)->getValue());
        self::assertSame(PresetLimits::DESCRIPTION_LENGTH, mb_strlen($this->stored($id)));
        self::assertSame(['Filter preset "Only Remuxes" was changed. Its description was longer than ' . PresetLimits::DESCRIPTION_LENGTH . ' characters. It was cut to ' . PresetLimits::DESCRIPTION_LENGTH . '.'], $skipped);
    }

    /**
     * A description longer than the limit is cut where it reaches it, and a cut that falls after a
     * joiner of an emoji or before a wide space leaves no invisible character at the end, so the cut
     * description reads back the same from its file, its settings file, and its export.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function cutsAtAnInvisibleCharacter(): iterable
    {
        yield 'a joiner of an emoji' => [str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 2) . "👨\u{200D}👩 and more words", str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 2) . '👨'];
        yield 'a wide space' => [str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 1) . "\u{3000}and more words", str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 1)];
        yield 'a space that does not break' => [str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 1) . "\u{00A0}and more words", str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 1)];
    }

    #[DataProvider('cutsAtAnInvisibleCharacter')]
    public function testADescriptionCutAtTheLimitEndsOnACharacterThatShows(string $long, string $cut): void
    {
        $file = (string) json_encode([...(array) json_decode(SamplePresets::filter(), true), 'description' => $long]);
        self::assertSame($cut, $this->checked('filter', $file)['description'], 'A preset file.');

        $repository = $this->service(UiPresetRepository::class);
        $id = $this->saved('filter', $this->checked('filter', SamplePresets::filter())['config'], ['name' => 'Cut Words']);
        $row = ['type' => 'filter', 'name' => 'Cut Words', 'config' => $this->checked('filter', SamplePresets::filter())['config'], 'description' => $long];
        $skipped = [];
        self::assertSame(1, $repository->importUserPresets([$row], $skipped)->getValue());
        self::assertSame($cut, $this->stored($id), 'A settings file.');

        $config = $this->checked('style', SamplePresets::style())['config'];
        $response = $this->service(MediaTablePresetController::class)->exportStylePreset($this->post(['name' => 'A Draft', 'description' => $long, 'config_json' => (string) json_encode($config)]));
        self::assertSame($cut, $this->responseValue($response, 'data.description'), 'The export of a style the builder holds.');
    }

    public function testARenamePresetTakesOneAndAnOverwriteKeepsIt(): void
    {
        $controller = $this->service(MediaTablePresetController::class);
        $fields = ['name' => 'Clean Names', 'mode' => 'current_name', 'rules_json' => '{"replace_dots":true}', 'preset_id' => ''];
        $response = $controller->saveRenamePreset($this->post($fields + ['description' => self::WORDS]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $id = Cast::toString($this->responseValue($response, 'data.saved_preset_id'));
        self::assertSame(self::WORDS, $this->listed($response, $id)['description'] ?? null);

        $controller->saveRenamePreset($this->post(['preset_id' => $id] + $fields));
        self::assertSame(self::WORDS, $this->stored($id));
        $tooLong = $controller->saveRenamePreset($this->post($fields + ['description' => str_repeat('a', PresetLimits::DESCRIPTION_LENGTH + 1)]));
        self::assertSame(400, $tooLong->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function listed(Response $response, string $id): array
    {
        foreach (Cast::toList($this->responseValue($response, 'data.presets')) as $preset) {
            $preset = Cast::toStringKeyedArray($preset);
            if (Cast::toString($preset['id'] ?? '') === $id) {
                return $preset;
            }
        }

        return self::fail("Preset {$id} is not listed.");
    }

    private function stored(string $id): string
    {
        return Cast::toString($this->db->querySingle('SELECT description FROM ui_presets WHERE id = ' . (int) $id));
    }

    /** @return array{name: string, description: string, config: array<array-key, mixed>, source: array<string, mixed>|null} */
    private function checked(string $kind, string $file): array
    {
        $response = $this->service(MediaTablePresetController::class)->checkImportedPreset($this->post(['type' => $kind, 'file' => $file]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var array{name: string, description: string, config: array<array-key, mixed>, source: array<string, mixed>|null} */
        return $this->responseValue($response, 'data');
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<string, string> $fields
     */
    private function save(string $kind, array $config, array $fields = []): Response
    {
        $controller = $this->service(MediaTablePresetController::class);
        $body = match ($kind) {
            'column' => ['columns_json' => (string) json_encode($config)],
            'filter' => ['rules_json' => (string) json_encode($config['rules'] ?? []), 'additional_files' => Cast::toString($config['additional_files'] ?? '')],
            default  => ['config_json' => (string) json_encode($config)],
        };
        $request = $this->post($fields + $body + ['name' => 'A Preset', 'preset_id' => '']);

        return match ($kind) {
            'column' => $controller->saveColumnPreset($request),
            'filter' => $controller->saveFilterPreset($request),
            default  => $controller->saveStylePreset($request),
        };
    }

    /**
     * @param array<array-key, mixed> $config
     * @param array<string, string> $fields
     */
    private function saved(string $kind, array $config, array $fields = []): string
    {
        $response = $this->save($kind, $config, $fields);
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
            default  => $controller->exportStylePreset($this->post([
                'preset_id' => $id,
                'name' => 'A Preset',
                'description' => $this->stored($id),
                'config_json' => Cast::toString($this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = ' . (int) $id)),
            ])),
        };
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        /** @var array<string, mixed> */
        return $this->responseValue($response, 'data');
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/media/presets', [], [], $body, ['Accept' => 'application/json']);
    }
}
