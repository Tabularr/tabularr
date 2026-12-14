<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskPresetUsage;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Controllers\TaskPresetPageController;
use App\Web\Help\HelpTopic;
use App\Web\Help\HelpTopics;
use App\Web\Http\Request;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/** The Task presets page lists presets by task with what uses each, and offers tasks with options. */
final class TaskPresetPageControllerTest extends TestCase
{
    private TaskPresetRepository&Stub $presets;

    /** @var array<string, array<mixed>> */
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->presets = self::createStub(TaskPresetRepository::class);
    }

    public function testTheListGroupsPresetsByTaskAndNamesWhatUsesEach(): void
    {
        $editTracks = TaskKeys::of(EditTracks::class);
        $clean = TaskKeys::of(CleanSubtitleFiles::class);
        $this->presets->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(1, 'English audio first', $editTracks),
            $this->preset(2, 'Keep forced', $clean),
            $this->preset(3, 'Spare <copy>', $editTracks),
        ]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([
            1 => new TaskPresetUsage(['Nightly sweep', 'Weekly sweep'], ['Sonarr imports']),
        ]));

        $html = $this->controller()->listPartial(new Request('GET', '/settings/task-presets/list'))->getBody();

        $clean = (string) strpos($html, 'Clean Subtitle Files');
        self::assertLessThan(strpos($html, 'Edit Tracks'), (int) $clean, 'tasks sort by label');
        self::assertStringContainsString('data-preset-id="1"', $html);
        self::assertStringContainsString('data-task-key="' . $editTracks . '"', $html);
        self::assertStringContainsString('Schedules: Nightly sweep, Weekly sweep', $html);
        self::assertStringContainsString('Triggers: Sonarr imports', $html);
        self::assertSame(2, substr_count($html, '<span class="data-table__none">—</span>'), 'unused presets show a dash');
        self::assertStringContainsString('Spare &lt;copy&gt;', $html);
        self::assertSame(3, substr_count($html, 'class="task-presets-row"'));
        foreach (['"edit"', '"rename"', '"duplicate"', '"copy-json"', '"delete"'] as $action) {
            self::assertStringContainsString(htmlspecialchars($action, ENT_QUOTES), $html);
        }
    }

    public function testATasksGroupRowOpensItsHelpPageOnceOneClaimsIt(): void
    {
        $editTracks = TaskKeys::of(EditTracks::class);
        $clean = TaskKeys::of(CleanSubtitleFiles::class);
        $this->presets->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(1, 'English audio first', $editTracks),
            $this->preset(2, 'Keep forced', $clean),
        ]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('helpTopics', new HelpTopics([HelpTopic::task($clean)]));

        $html = $this->controller($renderer)->listPartial(new Request('GET', '/settings/task-presets/list'))->getBody();

        self::assertStringContainsString('Clean Subtitle Files <button type="button" class="btn btn--link" data-action="help.open" data-help-topic="task:' . $clean . '">Learn More</button></th>', $html);
        self::assertStringNotContainsString('data-help-topic="task:' . $editTracks . '"', $html);
    }

    public function testAnEmptyListSaysHowToStartOne(): void
    {
        $this->presets->method('listAll')->willReturn(Result::successWithArray([]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));

        $html = $this->controller()->listPartial(new Request('GET', '/settings/task-presets/list'))->getBody();

        self::assertStringContainsString('No task presets yet. New Preset starts one.', strip_tags($html));
        self::assertStringNotContainsString('<table', $html);
    }

    public function testAReadFailureIsShownAboveAnEmptyList(): void
    {
        $this->presets->method('listAll')->willReturn(Result::databaseFailure('no such table: task_presets'));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));

        $html = $this->controller()->listPartial(new Request('GET', '/settings/task-presets/list'))->getBody();

        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('The database reported an error.', $html);
    }

    /**
     * New Preset leaves out a task that nothing can start with a preset, such as Install Update,
     * Empty Trash, or Finish Restores, though its dialog shows options, and keeps every task that
     * Run Task, a schedule, or a trigger starts with one.
     */
    public function testNewPresetOffersOnlyTasksThatSomethingCanStartWithAPreset(): void
    {
        $this->presets->method('listAll')->willReturn(Result::successWithArray([]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));
        $registry = new TaskRegistry();

        $this->controller($this->capturingRenderer())->index(new Request('GET', '/settings/task-presets'));

        $labels = [];
        $kinds = $this->rendered['pages/settings/task-presets.php']['taskKinds'] ?? null;
        self::assertIsArray($kinds);
        foreach ($kinds as $kind) {
            self::assertIsArray($kind);
            foreach (is_array($kind['services'] ?? null) ? $kind['services'] : [] as $service) {
                self::assertIsArray($service);
                $labels[] = $service['label'] ?? null;
            }
        }
        foreach (['Install Update', 'Empty Trash', 'Finish Restores', 'Export Support Logs', 'Restore File Version', 'Change Media Location', 'Clean Up After Media Manager Upgrades'] as $unusable) {
            self::assertNotContains($unusable, $labels);
        }
        foreach (['Edit Tracks', 'Remux', 'Retime Subtitle Files', 'Export Table View as CSV', 'Library Scan', 'Back Up Database'] as $usable) {
            self::assertContains($usable, $labels, $usable . ' is started with a preset by Run Task, a schedule, or a trigger.');
        }
        foreach ($registry->all() as $definition) {
            if (in_array($definition->getLabel(), $labels, true)) {
                self::assertTrue($definition->takesPresets(), $definition->getLabel());
            }
        }
    }

    /** A preset a person saved for a task that nothing can start with a preset stays listed, with why nothing uses it. */
    public function testAPresetNothingCanUseStaysListedWithTheReason(): void
    {
        $this->presets->method('listAll')->willReturn(Result::successWithArray([
            $this->preset(4, 'Old trash rule', TaskKeys::of(\App\Tasks\System\TrashEmptySystemTask::class)),
            $this->preset(5, 'Keep forced', TaskKeys::of(CleanSubtitleFiles::class)),
        ]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));

        $html = $this->controller()->listPartial(new Request('GET', '/settings/task-presets/list'))->getBody();

        self::assertStringContainsString('data-preset-name="Old trash rule"', $html);
        self::assertStringContainsString('<span role="note">Nothing can use this preset, because Run Task, a schedule, and a trigger cannot start Empty Trash with a preset.</span>', $html);
        self::assertSame(1, substr_count($html, 'Nothing can use this preset'));
        self::assertSame(1, substr_count($html, '<span class="data-table__none">—</span>'), 'the preset a task can use shows a dash');
    }

    public function testNewPresetOffersOnlyTasksWhoseDialogShowsAnOption(): void
    {
        $this->presets->method('listAll')->willReturn(Result::successWithArray([]));
        $this->presets->method('usageByPreset')->willReturn(Result::successWithArray([]));
        $registry = new TaskRegistry();
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));

        $this->controller($this->capturingRenderer())->index(new Request('GET', '/settings/task-presets'));

        $kinds = $this->rendered['pages/settings/task-presets.php']['taskKinds'] ?? null;
        self::assertIsArray($kinds);
        $keys = [];
        foreach ($kinds as $kind) {
            self::assertIsArray($kind);
            self::assertSame('New Preset', $kind['title'] ?? null);
            self::assertIsArray($kind['services'] ?? null);
            foreach ($kind['services'] as $service) {
                self::assertIsArray($service);
                $keys[] = $service['value'] ?? null;
            }
        }
        self::assertContains(TaskKeys::of(EditTracks::class), $keys);
        $expected = array_keys(array_filter($registry->all(), static fn($definition): bool => $definition->takesPresets() && $presenter->present($definition)['options_schema'] !== []));
        sort($expected);
        sort($keys);
        self::assertSame($expected, $keys);
        self::assertLessThan(count($registry->all()), count($keys), 'a task with no options is left out');
        self::assertSame('task-presets', $this->rendered['layout.php']['activeNav'] ?? null);
    }

    /**
     * A Clean Subtitle Files preset string with the fields given over valid ones.
     *
     * @param array<string, mixed> $fields
     */
    private static function presetJson(array $fields = []): string
    {
        return (string) json_encode([
            'format' => 'task-preset', 'version' => 1, 'task_key' => TaskKeys::of(CleanSubtitleFiles::class),
            'task' => 'Clean Subtitle Files', 'name' => 'Keep <forced>', 'description' => '',
            'options' => ['skip_processed' => true, 'shade' => 'red'], ...$fields,
        ]);
    }

    public function testThePreviewShowsTheFinalNameTheOptionsAndWhatIsLeftOut(): void
    {
        $this->presets->method('freeName')->willReturn(Result::successWithString('Keep <forced> (2)'));

        $html = $this->controller()->importPreview(new Request('POST', '/settings/task-presets/import/preview', [], [], ['preset_json' => self::presetJson()]))->getBody();

        self::assertStringContainsString('data-import-ready="1"', $html);
        self::assertStringContainsString('Clean Subtitle Files', $html);
        self::assertStringContainsString('Keep &lt;forced&gt; (2)', $html);
        self::assertStringContainsString('A preset named “<bdi>Keep &lt;forced&gt;</bdi>” exists, so the import takes this name.', $html);
        self::assertStringContainsString('Skip Processed Files', $html);
        self::assertStringContainsString('&quot;shade&quot; is not an option of Clean Subtitle Files.', $html);
    }

    public function testThePreviewOfRefusedJsonSaysWhyAndCannotImport(): void
    {
        $html = $this->controller()->importPreview(new Request('POST', '/settings/task-presets/import/preview', [], [], ['preset_json' => self::presetJson(['version' => TaskPresetTransfer::VERSION + 1])]))->getBody();

        self::assertStringContainsString('data-import-ready="0"', $html);
        self::assertStringContainsString('A newer version of Tabularr wrote this preset, in format version ' . (TaskPresetTransfer::VERSION + 1) . '.', $html);
    }

    public function testAnEmptyTextHasNoPreview(): void
    {
        self::assertSame('', $this->controller()->importPreview(new Request('POST', '/settings/task-presets/import/preview', [], [], ['preset_json' => '  ']))->getBody());
    }

    public function testImportAnswersWithTheSavedPresetAndWhatWasLeftOut(): void
    {
        $this->presets->method('freeName')->willReturn(Result::successWithString('Keep <forced>'));
        $this->presets->method('createPreset')->willReturn(Result::successWithInt(41));

        $response = $this->controller()->import(new Request('POST', '/settings/task-presets/import', [], [], ['preset_json' => self::presetJson()]));

        self::assertSame(201, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertSame(['preset_id' => 41, 'preset_name' => 'Keep <forced>', 'problems' => ['"shade" is not an option of Clean Subtitle Files.']], $body['data'] ?? null);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function presetsThatNameRows(): iterable
    {
        yield 'libraries' => [TaskKeys::scan('scan'), ['library_ids' => [['name' => 'TV'], ['name' => 'Movies']]], 'Libraries to Cover', 'TV, Movies'];
        yield 'one library' => [TaskKeys::of(\App\Tasks\System\UpdateLibraryStatisticsSystemTask::class), ['library_id' => [['name' => 'TV']]], 'Library to Measure', 'TV'];
        yield 'connections' => [TaskKeys::of(\App\Tasks\System\SyncTitleTagsSystemTask::class), ['connection_ids' => [['name' => 'Sonarr', 'type' => 'sonarr']]], 'Connections to Sync', 'Sonarr'];
        yield 'a rename preset' => [TaskKeys::of(\App\Tasks\User\Rename\RenameFromTemplate::class), ['preset_id' => [['name' => 'By season']]], 'Template Preset', 'By season'];
    }

    /** @param array<string, mixed> $references */
    #[\PHPUnit\Framework\Attributes\DataProvider('presetsThatNameRows')]
    public function testThePreviewShowsWhatAnOptionNames(string $taskKey, array $references, string $label, string $value): void
    {
        $this->presets->method('freeName')->willReturnCallback(static fn(string $name): Result => Result::successWithString($name));
        $json = (string) json_encode(['format' => 'task-preset', 'version' => 1, 'task_key' => $taskKey, 'name' => 'Named', 'options' => new \stdClass(), 'references' => $references]);

        $html = $this->controller()->importPreview(new Request('POST', '/settings/task-presets/import-preview', [], [], ['preset_json' => $json]))->getBody();

        self::assertStringContainsString('data-import-ready="1"', $html);
        self::assertStringContainsString($label . ': <span class="data-table__muted">' . $value . '</span>', $html);
    }

    public function testImportRefusesJsonOfAnUnknownTask(): void
    {
        $response = $this->controller()->import(new Request('POST', '/settings/task-presets/import', [], [], ['preset_json' => self::presetJson(['task_key' => 'deadbeef'])]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Tabularr has no task \"Clean Subtitle Files\" with the key \"deadbeef\".', $response->getBody());
    }

    private function controller(?ViewRenderer $renderer = null): TaskPresetPageController
    {
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('tok');
        $logger = self::createStub(LoggerInterface::class);
        $references = \Tests\Support\References\ReferenceDirectories::holding([
            'library'       => [['id' => 2, 'key' => 'movies', 'name' => 'Movies'], ['id' => 3, 'key' => 'tv', 'name' => 'TV']],
            'connection'    => [['id' => 6, 'key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr']],
            'rename_preset' => [['id' => 5, 'key' => '', 'name' => 'By season']],
        ]);

        return new TaskPresetPageController(
            $this->presets,
            new TaskRegistry(),
            new TaskDefinitionPresenter(RunOptionsFactory::with([])),
            $renderer ?? new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $csrf,
            new ResultHandler($logger),
            new MercureSettings('', null, null, false),
            new TaskPresetTransfer(
                $this->presets,
                new TaskRegistry(),
                new TaskPresetOptionsValidator(),
                new LaunchOptionSanitizer($logger),
                new TrackRecipeV2Parser(new TrackLanguageNormalizer(new LanguageUtils()), new TrackCustomRuleParser()),
                new \App\Tasks\Execution\TaskOptionReferences(new TaskRegistry()),
                $references,
                new ResultHandler($logger),
                $logger,
            ),
            new \App\Tasks\Execution\TaskOptionReferences(new TaskRegistry()),
            $references,
            $logger,
        );
    }

    /** A renderer that records each template's data and renders nothing. */
    private function capturingRenderer(): ViewRenderer
    {
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(function (string $template, array $data): string {
            $this->rendered[$template] = $data;
            return '';
        });

        return $renderer;
    }

    private function preset(int $id, string $name, string $taskKey): TaskPreset
    {
        return new TaskPreset($id, $name, $taskKey, '', [], '2026-10-26 10:00:00', '2026-10-26 10:00:00', null, null);
    }
}
