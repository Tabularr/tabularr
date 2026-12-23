<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A file, a folder, a preset, and a row of an installation are named by a person, and the line a run
 * ends with holds such names, so the run's line and Run Info show markup in them as text, whatever
 * state the run is in.
 */
final class RunInfoNamesAreEscapedTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const string NAME = 'A & B <img src=x onerror="alert(1)">';

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['queued', 'starting', 'running', 'canceling', 'completed', 'completed_with_errors', 'failed', 'canceled'] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('states')]
    public function testNamesAreTextInEveryState(string $status): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 42, 'task_key' => 'convert-mp4', 'status' => $status, 'trigger_source' => 'schedule', 'percent' => 10,
            'preset_name' => self::NAME, 'schedule_name' => self::NAME, 'target_summary' => self::NAME,
            'target_paths_json' => json_encode(['/media/' . self::NAME, '/media/' . self::NAME . '/Season 01'], JSON_THROW_ON_ERROR),
            'options_json' => json_encode(['output' => self::NAME, 'words' => [self::NAME, 'two'], 'connection' => 3], JSON_THROW_ON_ERROR),
            'error_message' => 'Stopped at ' . self::NAME, 'latest_log_line' => 'Working on ' . self::NAME, 'current_file' => '/media/' . self::NAME,
            'queued_at' => '2026-12-22 12:00:00', 'created_at' => '2026-12-22 12:00:00', 'updated_at' => '2026-12-22 12:01:00',
        ]));
        $run = static fn(mixed $value): array => ['value' => $value, 'source' => RunSettingSource::Run];
        $definition = ['label' => self::NAME, 'result_profile' => 'mutation', 'options' => [
            ['key' => 'output', 'label' => self::NAME, 'type' => 'text', 'group' => self::NAME],
            ['key' => 'words', 'label' => 'Words', 'type' => 'tags'],
            ['key' => 'connection', 'label' => 'Connection', 'type' => 'select', 'choices' => ['3' => self::NAME]],
        ]];
        $data = [
            'job' => $job, 'jobId' => 42, 'definition' => $definition, 'staysOpen' => self::NAME, 'scanScope' => self::NAME,
            'recordedSettings' => ['output' => $run(self::NAME), 'words' => $run([self::NAME, 'two']), 'connection' => $run('3')],
            'presetOptions' => ['output' => self::NAME], 'recordNames' => ['connection' => [self::NAME]],
            'runOver' => in_array($status, ['completed', 'completed_with_errors', 'failed', 'canceled'], true),
        ];
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('showIllustrations', true);
        $panel = $renderer->render('partials/task-monitor-side-panel.php', $data);
        $line = $renderer->render('partials/task-monitor-files.php', $data + ['files' => [], 'paging' => ['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1], 'tabCounts' => [], 'failureGroups' => [], 'tab' => \App\Tasks\Execution\History\TaskMonitorTab::All, 'csrfToken' => '', 'startedAtIso' => '', 'noopsClearedDays' => 0]);

        self::assertStringContainsString('A &amp; B &lt;img src=x', $panel);
        self::assertGreaterThan(3, substr_count($panel, '&lt;img src=x'), 'The option, the preset, and the paths are all drawn.');
        if (in_array($status, ['completed_with_errors', 'failed'], true)) {
            self::assertStringContainsString('&lt;img src=x', $line, 'The line the run ended with.');
        }
        foreach ([$panel, $line] as $html) {
            self::assertStringNotContainsString('<img src=x', $html);
            self::assertStringNotContainsString('&amp;lt;', $html, 'Nothing is escaped twice.');
        }
    }
}
