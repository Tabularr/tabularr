<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Subtitles\SubtitleConversionReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds what the manual, the guides, and the README say about the tasks to what the tasks declare,
 * where a change of a task leaves the text standing and no other test reads the two together.
 */
final class ManualFollowsTheTasksTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The containers a task takes that a text names only when the task takes them. */
    private const array CONTAINERS = ['mkv' => 'MKV', 'mp4' => 'MP4', 'm4v' => 'M4V', 'mov' => 'MOV'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $tasks = null;

    /** The General settings page names every task whose new files wait whatever Finished Output says there. */
    public function testTheGeneralPageNamesEveryTaskThatStartsAtAlwaysWait(): void
    {
        $row = self::lineWith('site/content/manual/settings/general.md', 'The list under {setting:tasks.default_finished_output}');
        preg_match('/a value of their own\. (.+?) start at \*Always Wait\*/', $row, $sentence);
        preg_match_all('/\{task:([0-9a-f]{8})\}/', $sentence[1] ?? '', $named);

        $declared = array_keys(array_filter(
            self::tasks(),
            static fn(array $task): bool => is_array($task['run_defaults'] ?? null) && ($task['run_defaults']['finished_output'] ?? null) === 'always-wait',
        ));
        self::assertEqualsCanonicalizing($declared, $named[1]);
    }

    /** The Task Dashboard page names every task whose Undo moves files back to their folder. */
    public function testTheDashboardPageNamesEveryTaskWithUndoMove(): void
    {
        preg_match_all('/\{task:([0-9a-f]{8})\}/', self::lineWith('site/content/manual/tasks/task-dashboard.md', '| *Undo Move* |'), $named);

        $files = array_map(static fn(string $class): string => str_replace(['App\\', '\\'], ['src/', '/'], $class) . '.php', RenameMoveList::MOVING_TASK_CLASSES);
        $declared = array_keys(array_filter(self::tasks(), static fn(array $task): bool => in_array($task['class_file'] ?? '', $files, true)));
        self::assertCount(count($files), $declared);
        self::assertEqualsCanonicalizing($declared, $named[1]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function keptLanguages(): iterable
    {
        yield 'audio' => ['3bb18fdb', 'audio-tasks/remove-audio-in-other-languages.md', 'Every audio track is in '];
        yield 'subtitles' => ['5cf91dee', 'subtitle-tasks/remove-subtitles-in-other-languages.md', 'Every subtitle track is in '];
    }

    /** A page that quotes the reason of a file with nothing to remove names the default languages as the task does. */
    #[DataProvider('keptLanguages')]
    public function testThePageNamesTheDefaultLanguagesAsTheTaskDoes(string $key, string $page, string $opening): void
    {
        $options = self::tasks()[$key]['options'] ?? [];
        self::assertIsArray($options);
        $defaults = array_column($options, 'default', 'key')['languages_to_keep'] ?? null;
        self::assertIsArray($defaults);
        $names = SubtitleConversionReport::languageNames(new LanguageUtils(), array_values(array_filter($defaults, is_string(...))));

        $text = self::read('site/content/manual/' . $page);
        self::assertGreaterThan(0, substr_count($text, $opening));
        self::assertSame(substr_count($text, $opening), substr_count($text, $opening . $names));
    }

    /**
     * A task's description that lists the containers it works on, as in "MKV, MP4, M4V, and MOV files",
     * lists the ones the task declares. Mark Commentary Tracks takes a MOV only to say why it leaves it.
     */
    public function testADescriptionThatListsContainersListsTheOnesTheTaskTakes(): void
    {
        $wrong = [];
        $checked = 0;
        foreach (self::tasks() as $task) {
            $taken = is_array($task['run_defaults'] ?? null) ? $task['run_defaults']['include_extensions'] ?? null : null;
            $description = is_string($task['description'] ?? null) ? $task['description'] : '';
            if (!is_array($taken) || $task['label'] === 'Mark Commentary Tracks' || preg_match('/MKV(?:, \w+)*,? and \w+ files/', $description, $list) !== 1) {
                continue;
            }
            $names = array_values(array_intersect_key(self::CONTAINERS, array_flip(array_filter($taken, is_string(...)))));
            if ($names === []) {
                continue;
            }
            $checked++;
            foreach ($names as $name) {
                if (preg_match('/\b' . $name . '\b/', $list[0]) !== 1) {
                    $wrong[] = (is_string($task['label']) ? $task['label'] : '') . ' leaves out ' . $name;
                }
            }
        }

        self::assertGreaterThan(3, $checked);
        self::assertSame([], $wrong);
    }

    /** The option that cleans what Extract Subtitles wrote names each format the cleaner writes. */
    public function testExtractSubtitlesNamesTheFormatsItCleans(): void
    {
        $options = self::tasks()['df956d14']['options'] ?? [];
        self::assertIsArray($options);
        $description = array_column($options, 'description', 'key')['clean_subtitle_text'] ?? '';
        self::assertIsString($description);
        self::assertStringContainsString(SubtitleFormat::cleanableNames('and'), $description);
    }

    /** @return iterable<string, array{string}> */
    public static function macToolSteps(): iterable
    {
        yield 'the README' => ['README.md'];
        yield 'the Mac guide' => ['site/content/guides/getting-started/mac-app.md'];
        yield 'the download page' => ['site/content/releases.yaml'];
    }

    /** Tabularr finds a tool Homebrew installs while it runs, so no Mac step restarts the server for one. */
    #[DataProvider('macToolSteps')]
    public function testNoMacStepRestartsTheServerToFindATool(string $path): void
    {
        $text = self::read($path);
        self::assertStringContainsString('brew install ffmpeg media-info mkvtoolnix fswatch tesseract', $text);
        self::assertDoesNotMatchRegularExpression('/Start Server\*?,? so the server finds/', $text);
    }

    /** A page that says why no media server lists a waiting copy names the ending that keeps the copy out. */
    public function testAPageThatSaysNoServerListsAWaitingCopyNamesItsEnding(): void
    {
        $pages = glob(self::ROOT . '/site/content/manual/*/*.md') ?: [];
        $found = 0;
        foreach ($pages as $page) {
            foreach (explode("\n", (string) file_get_contents($page)) as $line) {
                if (str_contains($line, 'no media server lists it')) {
                    $found++;
                    self::assertStringContainsString('`.tabularr-part`', $line, basename($page));
                }
            }
        }
        self::assertGreaterThan(0, $found);
    }

    /** @return array<string, array<string, mixed>> */
    private static function tasks(): array
    {
        if (self::$tasks === null) {
            $data = json_decode(self::read('site/data/tasks.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertIsArray($data['tasks'] ?? null);
            /** @var array<string, array<string, mixed>> $tasks */
            $tasks = $data['tasks'];
            self::$tasks = $tasks;
        }

        return self::$tasks;
    }

    private static function lineWith(string $path, string $opening): string
    {
        foreach (explode("\n", self::read($path)) as $line) {
            if (str_starts_with($line, $opening)) {
                return $line;
            }
        }
        self::fail("{$path} has no line that starts with {$opening}");
    }

    private static function read(string $path): string
    {
        $text = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($text);

        return $text;
    }
}
