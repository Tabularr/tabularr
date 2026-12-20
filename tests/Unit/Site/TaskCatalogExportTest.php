<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Site\Content\TaskCatalog;
use Site\Data\SiteData;
use Site\Markdown\TaskBlocks;

require_once __DIR__ . '/../../../tools/export-task-catalog.php';

/**
 * Holds `site/data/tasks.json` to the app, so a task page's generated blocks say what the
 * task declares today.
 */
final class TaskCatalogExportTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../..';

    public function testTheCatalogFileMatchesTheApp(): void
    {
        $file = self::REPOSITORY . '/site/' . TaskCatalog::FILE;

        self::assertFileExists($file);
        self::assertSame(
            site_task_catalog_json(self::REPOSITORY),
            (string) file_get_contents($file),
            "site/data/tasks.json is stale. Run:\n    php tools/export-task-catalog.php\n",
        );
    }

    /**
     * A name the app marks for its pages is written between asterisks in the catalog, as a manual
     * page writes it, and a badge's title, which the site shows as a tooltip, holds its words alone.
     * A mark itself is a character a font draws as nothing, so the site would show the name plain.
     */
    public function testTheCatalogWritesAMarkedNameBetweenAsterisksAndATitlePlain(): void
    {
        $json = site_task_catalog_json(self::REPOSITORY);

        self::assertStringNotContainsString(NameMark::OPEN, $json);
        self::assertStringNotContainsString(NameMark::CLOSE, $json);
        self::assertStringContainsString('"reason": "Output is waiting in *Staged Files*"', $json);
        self::assertMatchesRegularExpression('/"title": "[^"]*a restore in File History\."/u', $json);
    }

    public function testEveryBuiltInTaskIsInTheCatalogWithItsClassFile(): void
    {
        $catalog = site_task_catalog(self::REPOSITORY);
        $builtIn = array_keys((new TaskRegistry())->builtIn());
        sort($builtIn);

        self::assertSame($builtIn, array_keys($catalog['tasks']));
        foreach (array_keys($catalog['tasks']) as $key) {
            $file = self::at($catalog, 'tasks', $key, 'class_file');
            self::assertIsString($file);
            self::assertFileExists(self::REPOSITORY . '/' . $file, $key . ' names a class file that does not exist.');
            foreach (self::list($catalog, 'tasks', $key, 'skips') as $id) {
                self::assertIsString($id);
                self::assertArrayHasKey($id, $catalog['skips'], $key . ' names an engine skip the catalog lacks.');
            }
            foreach (self::list($catalog, 'tasks', $key, 'run_options') as $option) {
                self::assertIsString($option);
                self::assertArrayHasKey($option, $catalog['run_options'], $key . ' shows a run option the catalog lacks.');
            }
        }
    }

    /**
     * Restore in File History writes back what Edit Tracks and Remove Words from Track Titles change in
     * place, so their pages offer that way back and never say that a run cannot be undone.
     */
    public function testTheTasksWhoseEditsFileHistoryRestoresAreNotCalledIrreversible(): void
    {
        $blocks = new TaskBlocks(TaskCatalog::fromFile(self::REPOSITORY . '/site/' . TaskCatalog::FILE));

        foreach (['c89a360c' => 'Edit Tracks', '247a092a' => 'Remove Words from Track Titles'] as $key => $name) {
            $summary = $blocks->expand('<!-- task:summary ' . $key . ' -->')['markdown'];

            self::assertStringContainsString($name . ' changes the files you give it and keeps a way back', $summary);
            self::assertStringContainsString('Restore in File History', $summary);
            self::assertStringNotContainsString('cannot be undone', $summary);
        }
    }

    public function testEachTaskStatesWhatItsDeclarationsDecide(): void
    {
        $catalog = site_task_catalog(self::REPOSITORY);

        self::assertSame([], self::at($catalog, 'tasks', '0dd0c39e', 'needs', 'required_tools'), 'A file of one episode works without FFmpeg.');
        self::assertSame('A file it splits', self::at($catalog, 'tasks', '0dd0c39e', 'needs', 'tools_for', 0, 'files'));
        self::assertSame(['finished_output' => 'always-wait', 'skip_processed' => false, 'include_extensions' => ['@video']], self::at($catalog, 'tasks', '0dd0c39e', 'run_defaults'));
        self::assertSame(['@video'], self::at($catalog, 'tasks', '0dd0c39e', 'needs', 'file_types'), 'A folder run splits video files and leaves their sidecars alone.');
        self::assertTrue(self::at($catalog, 'tasks', '0dd0c39e', 'changes', 'leaves_disc_trees_whole'));
        self::assertContains('disc-tree', self::list($catalog, 'tasks', '0dd0c39e', 'skips'));
        self::assertContains('staged', self::list($catalog, 'tasks', '0dd0c39e', 'skips'));
        self::assertTrue(self::at($catalog, 'tasks', '0dd0c39e', 'options', 0, 'default'));
        self::assertSame(30, self::at($catalog, 'tasks', '0dd0c39e', 'options', 1, 'default'));
        self::assertSame('seconds', self::at($catalog, 'tasks', '0dd0c39e', 'options', 1, 'unit'));

        self::assertSame(['srt', 'vtt'], self::at($catalog, 'tasks', 'dca621c0', 'needs', 'file_types'));
        self::assertTrue(self::at($catalog, 'tasks', 'dca621c0', 'changes', 'resolves_sidecars'));
        self::assertSame(
            ['clean_first' => true, 'repair_timing' => false, 'break_long_lines' => false, 'merge_overlapping' => false],
            self::at($catalog, 'tasks', 'dca621c0', 'presets', 0, 'changes'),
            'A preset lists only the options it changes.',
        );
        self::assertSame(['clean_first' => true, 'remove_advertisements' => true], self::at($catalog, 'tasks', 'dca621c0', 'presets', 1, 'changes'), 'Standard Fix is the defaults with Subtitle Cleaning and Advertisements on, so it changes those two.');

        self::assertSame('system', self::at($catalog, 'tasks', 'bb3ab062', 'scope'));
        self::assertSame([], self::at($catalog, 'tasks', 'bb3ab062', 'skips'), 'A system task passes through no per-file skip.');
        self::assertSame([], self::at($catalog, 'tasks', 'bb3ab062', 'run_options'));
        self::assertFalse(self::at($catalog, 'tasks', 'bb3ab062', 'options', 0, 'in_picker'));

        self::assertNotContains('read-only', self::list($catalog, 'tasks', '5b39c7e4', 'skips'), 'A task that writes nothing is never refused by read only.');
        self::assertNotContains('gone', self::list($catalog, 'tasks', '5b39c7e4', 'skips'));

        // A task that changes files passes over a file whose output from another task waits,
        // right after its own waiting output, and a task that only reads does not.
        $splitSkips = self::list($catalog, 'tasks', '0dd0c39e', 'skips');
        $staged = array_search('staged', $splitSkips, true);
        self::assertIsInt($staged);
        self::assertSame($staged + 1, array_search('staged-by-other-task', $splitSkips, true));
        self::assertNotContains('staged-by-other-task', self::list($catalog, 'tasks', '5b39c7e4', 'skips'));
        self::assertNotContains('staged-by-other-task', self::list($catalog, 'tasks', '484d8c6c', 'skips'), 'Accept Staged Output installs the waiting outputs.');
    }

    /**
     * An option lists the names its description and warning mention, as Run Task marks them through
     * TaskOptionNames, so the website's task page marks the same names.
     */
    public function testAnOptionListsTheNamesItsTextsMentionAsRunTaskMarksThem(): void
    {
        $catalog = site_task_catalog(self::REPOSITORY);
        $named = 0;
        foreach (self::list($catalog, 'tasks') as $key => $task) {
            self::assertIsArray($task);
            foreach (is_array($task['options'] ?? null) ? $task['options'] : [] as $option) {
                self::assertIsArray($option);
                if (!isset($option['names'])) {
                    continue;
                }
                $named++;
                self::assertIsArray($option['names']);
                foreach ($option['names'] as $name) {
                    self::assertIsString($name);
                    $texts = (is_string($option['description'] ?? null) ? $option['description'] : '') . "\n" . (is_string($option['warning'] ?? null) ? $option['warning'] : '');
                    self::assertStringContainsString($name, $texts, $key . ' lists a name its texts do not hold.');
                }
            }
        }

        self::assertGreaterThanOrEqual(40, $named, 'Run Task marks names in more than 90 options.');
    }

    /**
     * A task's own reasons come from its `#[SkipReason]` constants with their placeholders,
     * a trait the task uses adds its own, and a task that declares none has no `own_skips`.
     */
    public function testATaskListsTheReasonsItDeclares(): void
    {
        $catalog = site_task_catalog(self::REPOSITORY);

        self::assertSame(
            [
                'The file holds {episodes}',
                'The episodes belong to no season',
                'The filename carries no episode number',
                'The name has no multi-episode format, such as S01E01-E02',
                'No break between the episodes was found near {times}, so the file is not split',
                'Two cuts fall {gap} seconds apart, at {first} and {second}, so a part would be shorter than a minute and the file is not split',
            ],
            array_column(self::list($catalog, 'tasks', '0dd0c39e', 'own_skips'), 'reason'),
        );
        foreach (self::list($catalog, 'tasks', '0dd0c39e', 'own_skips') as $skip) {
            self::assertIsArray($skip);
            self::assertIsString($skip['when'] ?? null);
            self::assertStringEndsWith('.', $skip['when']);
        }
        self::assertSame(
            ['{resolution}, the most common resolution in the season', 'No resolution in the filename, so *Ignore Unknown Resolutions* leaves the file out of the comparison'],
            \array_slice(array_column(self::list($catalog, 'tasks', '5b39c7e4', 'own_skips'), 'reason'), 3),
        );
        self::assertArrayNotHasKey('own_skips', (array) self::at($catalog, 'tasks', '09d9afa7'));
        self::assertSame(['FFmpeg cannot decode OptimFROG audio', 'FFmpeg cannot decode TAK audio that TAK 1 wrote'], array_column(self::list($catalog, 'tasks', '0c099b81', 'own_skips'), 'reason'));

        self::assertSame(
            [
                'The subtitle needs no fix', 'The file holds no subtitles',
                '*Fix Subtitle Files* works on SRT and WebVTT files, so the {format} file was left as it is. *Convert Subtitle Files* makes an SRT file of it',
                'Not named by the plan',
                'Could not be read to compare with its preview', '{file} changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again',
                'Cue choices are not accepted by this task',
            ],
            array_column(self::list($catalog, 'tasks', 'dca621c0', 'own_skips'), 'reason'),
            'A reason declared in a trait the task uses is listed after its own.',
        );
    }

    /**
     * An option whose default is below its minimum is one the page that starts the task always
     * fills in, such as the version Restore File Version puts back, so `tasks.json` marks it and its task
     * page shows "Filled in by the page" rather than a default the option refuses.
     */
    public function testAnOptionWhoseDefaultIsBelowItsMinimumIsFilledInByThePage(): void
    {
        $catalog = TaskCatalog::fromFile(self::REPOSITORY . '/site/' . TaskCatalog::FILE);
        $blocks  = new TaskBlocks($catalog);
        $filled  = [];
        foreach ($catalog->keys() as $key) {
            $options = $catalog->task($key)['options'] ?? [];
            self::assertIsArray($options);
            $table = $blocks->expand('<!-- task:options ' . $key . ' -->')['markdown'];
            foreach ($options as $option) {
                self::assertIsArray($option);
                self::assertIsString($option['key'] ?? null);
                self::assertIsString($option['label'] ?? null);
                $default = $option['default'] ?? null;
                $min     = $option['min'] ?? null;
                $below   = (is_int($default) || is_float($default)) && (is_int($min) || is_float($min)) && $default < $min;
                self::assertSame($below, ($option['filled_by_page'] ?? false) === true, $key . ' ' . $option['key'] . ' marks the page filling it in only when its default is below its minimum.');
                if ($below) {
                    $filled[] = $key . ' ' . $option['key'];
                    self::assertStringContainsString('| *' . $option['label'] . '* | Filled in by the page |', $table);
                }
            }
        }

        self::assertContains('397a792f restore_media_file_id', $filled, 'Version to Restore of Restore File Version is filled in by File History.');
        self::assertStringContainsString(
            '| *Version to Restore* | Filled in by the page | This version returns to its path. At least 1. |',
            $blocks->expand('<!-- task:options 397a792f -->')['markdown'],
        );
    }

    public function testEveryRunOptionNamesTheSettingThatSetsItsDefault(): void
    {
        $catalog = site_task_catalog(self::REPOSITORY);

        self::assertSame('tasks.default_skip_processed', self::at($catalog, 'run_options', 'skip_processed', 'setting'));
        self::assertSame('tasks.default_finished_output', self::at($catalog, 'run_options', 'finished_output', 'setting'));
        self::assertSame('', self::at($catalog, 'run_options', 'log_reasoning', 'setting'));
    }

    public function testTheSiteReadsTheCatalogFromTheFileOrThePreparedData(): void
    {
        $data = SiteData::load(self::REPOSITORY . '/site');

        self::assertSame('Split Multi-Episode Files', $data->tasks()->task('0dd0c39e')['label'] ?? null);
        self::assertSame($data->tasks()->toArray(), SiteData::build(self::REPOSITORY . '/site')['tasks']);
    }

    /**
     * The value at a path of nested arrays, asserting each step is an array that holds it.
     *
     * @param array<mixed> $data
     */
    private static function at(array $data, string|int ...$path): mixed
    {
        $value = $data;
        foreach ($path as $step) {
            self::assertIsArray($value);
            self::assertArrayHasKey($step, $value);
            $value = $value[$step];
        }

        return $value;
    }

    /**
     * The list at a path, as `at()` reads it.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function list(array $data, string|int ...$path): array
    {
        $value = self::at($data, ...$path);
        self::assertIsArray($value);

        return $value;
    }
}
