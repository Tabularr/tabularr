<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Library\Restore\TrashSourceResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** History displays independent task states and signed changes between folder snapshots. */
final class MediaHistoryPresenterMutationTest extends TestCase
{
    /** Task disposition gives active and failed states precedence over successors. */
    #[DataProvider('statuses')]
    public function testTaskDispositionsNormalizeStatusAndRespectSuccessors(string $status, int $output, string $key, string $label, bool $noImpact): void
    {
        $vm = $this->presenter()->buildHistoryTaskViewModel([
            'task_key' => ' ffffff01 ', 'task_job_id' => 1, 'media_file_id' => 7,
            'new_media_file_id' => $output, 'result_status' => ' ' . strtoupper($status) . ' ',
            'task_job_status' => ' completed ', 'task_file_history_id' => 9, 'created_at' => '',
        ]);
        self::assertSame($key, $vm['disposition_key']);
        self::assertSame($label, $vm['result_label']);
        self::assertSame($noImpact, $vm['is_no_impact']);
        self::assertSame('history-task-row--' . $key, $vm['status_class']);
        self::assertSame('ffffff01', $vm['task_label'], 'An unregistered key shows itself.');
        self::assertSame('ffffff01', $vm['task_key']);
        self::assertSame(1, $vm['task_job_id']);
        self::assertSame(7, $vm['media_file_id']);
        self::assertSame($output, $vm['new_media_file_id']);
        self::assertSame(9, $vm['task_file_history_id']);
        self::assertSame('completed', $vm['task_job_status']);
        self::assertSame('', $vm['result_summary'], 'A row without a report has no summary.');
    }

    /**
     * An evaluated run row takes its result word from what it accomplished, so the word
     * agrees with the report under it.
     */
    #[DataProvider('accomplishments')]
    public function testAnEvaluatedRowIsWordedByItsEffect(?string $effect, ?int $matched, string $key, string $label, bool $noImpact): void
    {
        $vm = $this->presenter()->buildHistoryTaskViewModel([
            'task_key' => 'ffffff01', 'task_job_id' => 1, 'media_file_id' => 7, 'result_status' => 'evaluated',
            'task_job_status' => 'completed', 'task_file_history_id' => 9, 'created_at' => '',
            'effect' => $effect, 'matched' => $matched,
        ]);

        self::assertSame([$key, $label, $noImpact], [$vm['disposition_key'], $vm['result_label'], $vm['is_no_impact']]);
    }

    /** @return iterable<string, array{string|null, int|null, string, string, bool}> */
    public static function accomplishments(): iterable
    {
        yield 'changed in place' => ['changed', null, 'changed', 'Changed', false];
        yield 'a dry run' => ['would_change', null, 'unchanged', 'Would Change', true];
        yield 'waiting in Staged files' => ['staged', null, 'unchanged', 'Staged', false];
        yield 'rejected' => ['rejected', null, 'unchanged', 'Rejected', true];
        yield 'a finder hit' => [null, 1, 'found', 'Found', false];
        yield 'nothing' => [null, 0, 'unchanged', 'No Change', true];
    }

    /** A finder's hit reads in the task's own match word. */
    public function testAFinderHitReadsInTheTasksMatchWord(): void
    {
        $vm = $this->presenter((new TaskRegistry())->all())->buildHistoryTaskViewModel([
            'task_key' => '15b5854f', 'task_job_id' => 1, 'media_file_id' => 7, 'result_status' => 'evaluated',
            'task_job_status' => 'completed', 'task_file_history_id' => 9, 'created_at' => '', 'matched' => 1,
        ]);

        self::assertSame(['found', 'Untracked'], [$vm['disposition_key'], $vm['result_label']]);
    }

    /** A finder's hit reads in the match word its run stored, after the task's word changes. */
    public function testAFinderHitReadsInItsRunsMatchWord(): void
    {
        $vm = $this->presenter((new TaskRegistry())->all())->buildHistoryTaskViewModel([
            'task_key' => '15b5854f', 'task_job_id' => 1, 'media_file_id' => 7, 'result_status' => 'evaluated',
            'task_job_status' => 'completed', 'task_file_history_id' => 9, 'created_at' => '', 'matched' => 1,
            'result_match_word' => 'Orphaned',
        ]);

        self::assertSame(['found', 'Orphaned'], [$vm['disposition_key'], $vm['result_label']]);
    }

    /** A row whose run is still in runtime.db shows the run's report summary. */
    public function testATaskRowShowsItsReportSummary(): void
    {
        $vm = $this->presenter()->buildHistoryTaskViewModel([
            'task_key' => 'ffffff01', 'task_job_id' => 1, 'media_file_id' => 7, 'result_status' => 'evaluated',
            'task_job_status' => 'completed', 'task_file_history_id' => 9, 'created_at' => '',
            'report_summary' => 'No English ASS subtitle',
        ]);

        self::assertSame('No English ASS subtitle', $vm['result_summary']);
    }

    /** @return iterable<string, array{string, int, string, string, bool}> */
    public static function statuses(): iterable
    {
        foreach (['failed' => ['failed', 'Failed', false],
            'running' => ['running', 'Processing', false], 'queued' => ['queued', 'Queued', true],
            'success' => ['changed', 'Changed', false], 'skipped' => ['skipped', 'Skipped', true],
            'found' => ['found', 'Found', false], 'evaluated' => ['unchanged', 'No Change', true],
            'completed' => ['completed', 'Completed', true], 'unrecognized' => ['unknown', 'Unrecognized', false]] as $status => [$key, $label, $noImpact]) {
            yield $status . ' in place' => [$status, 7, $key, $label, $noImpact];
            if (in_array($status, ['failed', 'running', 'queued'], true)) {
                yield $status . ' with successor' => [$status, 8, $key, $label, $noImpact];
            } else {
                yield $status . ' with successor' => [$status, 8, 'changed', 'Changed', false];
            }
        }
    }

    /** Folder snapshots retain signed changes and reverse the displayed rows. */
    public function testFolderChangesRetainInputCountsAndReverseOnlyTheTable(): void
    {
        $buckets = [];
        foreach ([0, 100, 50, 50] as $i => $size) {
            $buckets[10 + $i] = ['start_at_ts' => 1704067200 + $i * 86400, 'end_at_ts' => 1704153600 + $i * 86400,
                'total_size_bytes' => $size, 'file_count' => $i + 1];
        }
        $vm = $this->presenter()->buildFolderHistoryViewModel(['granularity' => 'day', 'buckets' => $buckets], '/library/show', 'week');
        self::assertSame('/library/show', $vm['path']);
        self::assertSame('day', $vm['granularity']);
        self::assertSame('week', $vm['requested_granularity']);
        self::assertSame(4, $vm['bucket_count']);
        self::assertSame('', $vm['empty_message']);
        self::assertIsArray($vm['buckets']);
        self::assertSame([50, 50, 100, 0], array_column($vm['buckets'], 'total_size_bytes'));
        self::assertSame([4, 3, 2, 1], array_column($vm['buckets'], 'file_count'));
        self::assertSame([0, -50, 100, 0], array_column($vm['buckets'], 'change_bytes'));
        self::assertSame(['0 B', '▼ 50 B', '▲ 100 B', '—'], array_column($vm['buckets'], 'change_label'));
        self::assertSame(['+0.0%', '-50.0%', 'New', '—'], array_column($vm['buckets'], 'change_percent_label'));
        self::assertSame(['neutral', 'danger', 'success', 'neutral'], array_column($vm['buckets'], 'change_tone'));
        self::assertSame(['50 B', '50 B', '100 B', '0 B'], array_column($vm['buckets'], 'total_size_label'));
        self::assertIsString($vm['charts_html']);
        self::assertStringContainsString('points="0.00,100.00 33.33,0.00 66.67,50.00 100.00,50.00"', $vm['charts_html'], 'The chart runs oldest first.');
        self::assertIsArray($vm['granularity_options']);
        self::assertSame(['day', 'week', 'month', 'year'], array_column($vm['granularity_options'], 'value'));
    }

    /** Empty folder histories preserve the selected granularity. */
    public function testAnEmptyFolderKeepsTheRequestedGranularityAndEmptyMessage(): void
    {
        $vm = $this->presenter()->buildFolderHistoryViewModel(['granularity' => 'year', 'buckets' => []], '/library', 'year');
        self::assertSame('year', $vm['granularity']);
        self::assertSame(0, $vm['bucket_count']);
        self::assertSame([], $vm['buckets']);
        self::assertSame('', $vm['charts_html']);
        self::assertSame('No file activity recorded for this folder.', $vm['empty_message']);
    }

    /** Presenter fixtures isolate environment services and pin formatting collaborators. */
    /** @param array<string, \App\Tasks\Execution\Models\TaskDefinition> $definitions */
    private function presenter(array $definitions = []): MediaHistoryPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['general.timezone', 'UTC'], ['general.date_format', 'iso']]);
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('all')->willReturn($definitions);
        $bytes = new ByteFormatter();
        return new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            $bytes,
            $registry,
            new DateFormatterFactory($config, new AutomaticSettings()),
            self::createStub(TrashSourceResolver::class),
            self::createStub(WritePolicy::class),
            self::noTrackReverts(),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    private static function noTrackReverts(): TrackPropertyReverter
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return $reverter;
    }
}
