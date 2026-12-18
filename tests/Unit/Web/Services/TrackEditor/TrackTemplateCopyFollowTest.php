<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V352TrackAndStarterCopiesFollowTheirTemplate;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\MediaTable\Presets\TemplateRecord;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\TrackEditor\TrackPresetTemplates;
use App\Web\Services\TrackEditor\TrackTemplateCopyFollow;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An Edit Tracks preset that Templates saved from a track template follows the template while nobody
 * changes it: when a newer Tabularr ships another form of the template, the next start gives the copy
 * that form in the language it was saved in, and a copy a person changed in any way, its name included,
 * is their own for good.
 */
#[ReadsFolders('web/assets/templates')]
final class TrackTemplateCopyFollowTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string APP_DIR = __DIR__ . '/../../../../..';

    /** A newer form of English First: subtitles keep their order, and the description says so. */
    private const string NEWER_DESCRIPTION = 'Puts English audio first and makes it the default. Subtitles keep their order.';

    private SqliteConnection $db;
    private MainDatabase $main;
    private TaskPresetRepository $presets;
    private TrackPresetTemplates $templates;
    private TrackRecipeV2Parser $parser;
    private string $taskKey;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('track-copies');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new SchemaMigrator(new SystemMonotonicClock(), $this->main, $logger, new RuntimeDatabase($logger, $dir), new CacheSchema($logger), MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $tasks = new TaskRegistry();
        $this->taskKey = $tasks->keyFor(EditTracks::class);
        $this->parser = new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser());
        $this->presets = new TaskPresetRepository($this->main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger), $tasks);
        $this->templates = new TrackPresetTemplates(new PresetTemplateRepository($config, $logger), $this->presets, $tasks, $this->parser, new LanguageCatalog(new LanguageUtils()), $this->follow(self::APP_DIR), new ResultHandler($logger));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A copy saved in English and one saved in German take the newer form, the German one with German
     * where the template names English, and both keep their names. The shipped template, and a second
     * start, change nothing.
     */
    public function testAnUnchangedCopyFollowsANewerTemplateInItsLanguage(): void
    {
        $english = $this->import('en');
        $german = $this->import('de');
        self::assertSame(0, $this->assertSucceeded($this->follow(self::APP_DIR)->follow()), 'The shipped template is the one saved.');
        $newer = $this->newerTemplate();

        self::assertSame(2, $this->assertSucceeded($this->follow($newer)->follow()));

        $file = Cast::toStringKeyedArray(json_decode((string) file_get_contents($newer . '/web/assets/templates/tracks/english-first.json'), true, flags: JSON_THROW_ON_ERROR));
        $template = [
            'id'          => 'english-first',
            'name'        => Cast::toString($file['name'] ?? null),
            'category'    => Cast::toString($file['category'] ?? null),
            'description' => Cast::toString($file['description'] ?? null),
            'keywords'    => [],
            'preset_type' => 'tracks',
            'config'      => Cast::toStringKeyedArray($file['config'] ?? null),
        ];
        foreach ([$english => ['en', 'English', 'English First'], $german => ['de', 'German', 'German First']] as $presetId => [$code, $label, $name]) {
            $written = TrackTemplateLanguage::in($template, $code, $label);
            $copy = $this->assertSucceeded($this->presets->storedCopy($presetId));
            self::assertSame($name, $copy['name']);
            self::assertSame($written['description'], $copy['description']);
            $expected = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions(['track_recipe' => Cast::toStringKeyedArray($written['config'])], $this->parser));
            self::assertSame($expected['track_recipe'], $copy['options']['track_recipe'] ?? null, $code);
            self::assertSame($code === 'en' ? '' : 'de', TemplateRecord::fromJson($copy['template_json'])?->language);
        }
        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()), 'A second start changes nothing.');
    }

    /**
     * A start at which no track template changed reads the copies once and opens no write, because every
     * FrankenPHP worker runs the follow when it starts, before the first page it serves.
     */
    public function testAStartAtWhichNoTemplateChangedOpensNoWrite(): void
    {
        $this->import('en');
        $this->import('de');

        [$followed, $statements] = $this->db->recordingStatements(fn(): int => $this->assertSucceeded($this->follow(self::APP_DIR)->follow()));

        self::assertSame(0, $followed);
        self::assertSame([], array_values(array_filter($statements, static fn(string $sql): bool => preg_match('/^\s*(BEGIN|SAVEPOINT|INSERT|UPDATE|DELETE)\b/i', $sql) === 1)), 'A start at which no template changed opens no write.');
        self::assertCount(1, $statements, 'It reads the copies once.');
    }

    /**
     * A copy that still has its template's name takes the template's new name in its own language, as a
     * copy of a column template does, while a second copy with a number keeps its name. A copy keeps the
     * earlier name while another preset has the new one, and takes it at a later change of the template once
     * the name is free.
     */
    public function testACopyWithItsTemplatesNameTakesTheNewName(): void
    {
        $english = $this->import('en');
        $second = $this->import('en');
        $german = $this->import('de');
        $other = $this->import('de');
        $this->save($other, ['preset_name' => 'German Leads']);

        self::assertSame(3, $this->assertSucceeded($this->follow($this->newerTemplate(null, 'English Leads'))->follow()));

        $names = fn(): array => array_map(fn(int $id): string => $this->assertSucceeded($this->presets->storedCopy($id))['name'], [$english, $second, $german]);
        self::assertSame(['English Leads', 'English First (2)', 'German First'], $names());
        self::assertSame('English Leads', TemplateRecord::fromJson($this->assertSucceeded($this->presets->storedCopy($english))['template_json'])?->templateName);
        self::assertSame('German First', TemplateRecord::fromJson($this->assertSucceeded($this->presets->storedCopy($german))['template_json'])?->templateName);

        $this->save($other, ['preset_name' => 'Mine']);
        self::assertSame(3, $this->assertSucceeded($this->follow($this->newerTemplate(null, 'English Leads', 'Puts English audio first.'))->follow()));

        self::assertSame(['English Leads', 'English First (2)', 'German Leads'], $names());
    }

    /** A copy a person renamed keeps its form, because a rename makes the copy theirs. */
    public function testARenamedCopyIsThePersonsOwn(): void
    {
        $presetId = $this->import('en');
        $this->save($presetId, ['preset_name' => 'My Order']);
        $before = $this->assertSucceeded($this->presets->storedCopy($presetId));

        self::assertSame(0, $this->assertSucceeded($this->follow($this->newerTemplate())->follow()));

        self::assertSame($before, $this->assertSucceeded($this->presets->storedCopy($presetId)));
    }

    /** A copy a person changed and set back by hand stays theirs, as one they changed does. */
    public function testACopyChangedAndSetBackByHandStaysThePersonsOwn(): void
    {
        $described = $this->import('en');
        $original = $this->assertSucceeded($this->presets->storedCopy($described));
        $this->save($described, ['description' => 'Mine.']);
        $this->save($described, ['description' => $original['description']]);
        $renamed = $this->import('en');
        $name = $this->assertSucceeded($this->presets->storedCopy($renamed))['name'];
        $this->save($renamed, ['preset_name' => 'My Order']);
        $this->save($renamed, ['preset_name' => $name]);
        $kept = $this->import('en');
        $this->save($kept, []);

        self::assertSame(1, $this->assertSucceeded($this->follow($this->newerTemplate())->follow()), 'Only the copy saved without a change follows.');

        self::assertSame($original['description'], $this->assertSucceeded($this->presets->storedCopy($described))['description']);
        self::assertSame(self::NEWER_DESCRIPTION, $this->assertSucceeded($this->presets->storedCopy($kept))['description']);
    }

    /** A copy whose options changed without a save of a person's, such as by a restore, stays as it is. */
    public function testACopyChangedElsewhereStaysAsItIs(): void
    {
        $presetId = $this->import('en');
        self::assertTrue($this->db->exec("UPDATE task_presets SET options_json = json_set(options_json, '$.skip_processed', json('true')) WHERE id = $presetId"));
        $before = $this->assertSucceeded($this->presets->storedCopy($presetId));

        self::assertSame(0, $this->assertSucceeded($this->follow($this->newerTemplate())->follow()));

        self::assertSame($before, $this->assertSucceeded($this->presets->storedCopy($presetId)));
    }

    /** A copy whose template this version no longer ships stays as it is. */
    public function testACopyOfATemplateNoLongerShippedStaysAsItIs(): void
    {
        $presetId = $this->import('en');
        $newer = $this->newerTemplate();
        self::assertTrue(unlink($newer . '/web/assets/templates/tracks/english-first.json'));
        $before = $this->assertSucceeded($this->presets->storedCopy($presetId));

        self::assertSame(0, $this->assertSucceeded($this->follow($newer)->follow()));

        self::assertSame($before, $this->assertSucceeded($this->presets->storedCopy($presetId)));
    }

    /** A newer template that this install cannot read leaves the copy as it was, to follow a later one. */
    public function testATemplateThisInstallCannotReadLeavesTheCopy(): void
    {
        $presetId = $this->import('en');
        $before = $this->assertSucceeded($this->presets->storedCopy($presetId));

        self::assertSame(0, $this->assertSucceeded($this->follow($this->newerTemplate(['audio' => ['order' => ['mode' => 'shuffle']]]))->follow()));

        self::assertSame($before, $this->assertSucceeded($this->presets->storedCopy($presetId)));
    }

    /**
     * Every earlier form of every template, saved in English and in German as the import of its version
     * saved it, takes the present form in its own language through an update from an install that had
     * not upgraded its copies, and keeps its name. A German copy of a form that differs from the present
     * one only by `enm` beside `en` is the present form already, because both take German. On an install
     * that had upgraded its copies to version 1, a copy of a form retired in version 1 is a person's own.
     */
    public function testEveryEarlierFormTakesThePresentFormThroughAnUpdate(): void
    {
        $saved = [];
        foreach (self::tracks() as $id => $track) {
            $file = $this->template($id);
            foreach ($track['forms'] as $form) {
                if ($form['retired_in'] === 0) {
                    continue;
                }
                foreach (['en' => 'English', 'de' => 'German'] as $code => $label) {
                    $earlier = TrackTemplateLanguage::in([...$file, 'description' => $form['description'], 'config' => $form['recipe']], $code, $label);
                    $options = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions(['track_recipe' => TrackRecipeCodec::regenerateRuleIds(Cast::toStringKeyedArray($earlier['config']))], $this->parser));
                    $name = $this->assertSucceeded($this->presets->freeName($earlier['name'], $this->taskKey));
                    $presetId = $this->assertSucceeded($this->presets->createPreset($name, $this->taskKey, $earlier['description'], $options));
                    $saved[$presetId] = [$id, $code, $label, $name, $form['retired_in'], $this->isPresent($presetId, $id, $code, $label)];
                }
            }
        }
        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('track_presets.template_copies_version', '1')"));
        $logger = self::createStub(LoggerInterface::class);
        $noted = (new V352TrackAndStarterCopiesFollowTheirTemplate())->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger);
        self::assertTrue($noted->isSuccess(), $noted->getMessage());

        $followed = $this->assertSucceeded($this->follow(self::APP_DIR)->follow());

        $took = 0;
        foreach ($saved as $presetId => [$id, $code, $label, $name, $retired, $wasPresent]) {
            self::assertSame($name, $this->assertSucceeded($this->presets->storedCopy($presetId))['name']);
            self::assertSame($retired > 1 || $wasPresent, $this->isPresent($presetId, $id, $code, $label), "$name, retired in version $retired");
            $took += $retired > 1 && !$wasPresent ? 1 : 0;
        }
        self::assertSame($took, $followed);
        self::assertGreaterThan(0, $took);
    }

    /** Whether a preset holds the template's present form, written for a language. */
    private function isPresent(int $presetId, string $id, string $code, string $label): bool
    {
        $copy = $this->assertSucceeded($this->presets->storedCopy($presetId));
        $present = TrackTemplateLanguage::in($this->template($id), $code, $label);
        $options = $this->assertSucceeded(TrackRecipeCodec::normalizeOptions(['track_recipe' => Cast::toStringKeyedArray($present['config'])], $this->parser));

        return $copy['description'] === $present['description'] && self::withoutIds($copy['options']) === self::withoutIds($options);
    }

    private function import(string $language): int
    {
        return $this->assertSucceeded($this->templates->import('english-first', $language))['preset_id'];
    }

    /** @param array<string, mixed> $change */
    private function save(int $presetId, array $change): void
    {
        $copy = $this->assertSucceeded($this->presets->storedCopy($presetId));
        $saved = $this->presets->updatePreset($presetId, $change + [
            'preset_name' => $copy['name'],
            'task_key'    => $this->taskKey,
            'description' => $copy['description'],
            'options'     => $copy['options'],
        ]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
    }

    /** @return array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<int|string, mixed>} */
    private function template(string $id): array
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(self::APP_DIR);
        $found = $this->assertSucceeded((new PresetTemplateRepository($config, self::createStub(LoggerInterface::class)))->findTemplate('tracks', $id));
        if ($found === []) {
            self::fail("The track template $id is not shipped.");
        }

        return $found;
    }

    /** @return array<string, array{name: string, present: string, forms: list<array{retired_in: int, description: string, recipe: array<string, mixed>}>}> */
    private static function tracks(): array
    {
        /** @var array<string, array{name: string, present: string, forms: list<array{retired_in: int, description: string, recipe: array<string, mixed>}>}> */
        return json_decode(Cast::toString((new \ReflectionClassConstant(V352TrackAndStarterCopiesFollowTheirTemplate::class, 'TRACKS'))->getValue()), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function withoutIds(array $value): array
    {
        unset($value['id']);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn(mixed $part): mixed => is_array($part) ? self::withoutIds($part) : $part, $value);
    }

    private function follow(string $appDir): TrackTemplateCopyFollow
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);
        $logger = self::createStub(LoggerInterface::class);

        return new TrackTemplateCopyFollow(
            $this->presets,
            new TaskRegistry(),
            new PresetTemplateRepository($config, $logger),
            $this->parser,
            new LanguageCatalog(new LanguageUtils()),
            new MediaWriteTransaction($this->main, $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
            $logger,
        );
    }

    /**
     * An app folder whose English First is a newer form, with the subtitles' order left out, or with
     * `$recipe` in place of its recipe, with `$name` in place of its name when one is given, and with
     * `$description`.
     *
     * @param array<string, mixed>|null $recipe
     */
    private function newerTemplate(?array $recipe = null, ?string $name = null, string $description = self::NEWER_DESCRIPTION): string
    {
        $dir = $this->createTemporaryDirectory('newer-tracks');
        mkdir($dir . '/web/assets/templates/tracks', 0o777, true);
        foreach (glob(self::APP_DIR . '/web/assets/templates/tracks/*.json') ?: [] as $file) {
            self::assertTrue(copy($file, $dir . '/web/assets/templates/tracks/' . basename($file)));
        }
        $path = $dir . '/web/assets/templates/tracks/english-first.json';
        $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
        $config = Cast::toStringKeyedArray($template['config']);
        unset($config['text']);
        $template['config'] = $recipe === null ? $config : ['version' => 2] + $recipe;
        $template['description'] = $description;
        $template['name'] = $name ?? $template['name'];
        self::assertNotFalse(file_put_contents($path, json_encode($template, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)));

        return $dir;
    }
}
