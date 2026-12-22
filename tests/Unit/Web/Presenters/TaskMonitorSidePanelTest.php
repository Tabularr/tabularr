<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Library\References\ReferenceIndex;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskHistorySearch;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Web\Presenters\TaskMonitorSidePanel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;
use Tests\Support\Tasks\TaskKeys;

/**
 * The task monitor's Run info panel groups a run's options and tells a changed value from
 * a default.
 */
final class TaskMonitorSidePanelTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    #[DataProvider('triggerLabels')]
    public function testTriggerLabel(string $trigger, string $label): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'trigger_source' => $trigger, 'origin' => $trigger]));
        self::assertSame($label, TaskMonitorSidePanel::startedLabel($job));
    }

    /** The origin says who started the run, and a caller's label only follows it. */
    #[DataProvider('labelsNamingAnotherOrigin')]
    public function testALabelNamingAnotherOriginNeverChangesWhoStartedTheRun(string $origin, string $label, string $expected): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'trigger_source' => $label, 'origin' => $origin]));
        self::assertSame($expected, TaskMonitorSidePanel::startedLabel($job));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function labelsNamingAnotherOrigin(): iterable
    {
        yield 'API labeled manual' => ['external', 'manual', 'Started automatically by the API (manual)'];
        yield 'API labeled cli' => ['external', 'cli', 'Started automatically by the API (cli)'];
        yield 'API labeled schedule' => ['external', 'schedule', 'Started automatically by the API (schedule)'];
        yield 'API labeled catch-up' => ['external', 'schedule-catchup', 'Started automatically by the API (schedule-catchup)'];
        yield 'API labeled sonarr' => ['external', 'sonarr', 'Started automatically by the API (sonarr)'];
        yield 'API with its own label' => ['external', 'servarr', 'Started automatically by the API (servarr)'];
        yield 'script labeled manual' => ['script', 'manual', 'Started automatically by a script trigger (manual)'];
        yield 'API with the default label' => ['external', 'external', 'Started automatically by the API'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function triggerLabels(): iterable
    {
        yield 'manual' => ['manual', 'Started manually'];
        yield 'search-bar' => ['search-bar', 'Started manually from the search bar'];
        yield 'scan-all' => ['scan-all', 'Started manually by Scan Libraries'];
        yield 'schedule-manual' => ['schedule-manual', 'Started manually from its schedule'];
        yield 'cli' => ['cli', 'Started manually from the command line'];
        yield 'schedule' => ['schedule', 'Started on schedule'];
        yield 'schedule-catchup' => ['schedule-catchup', 'Started on schedule as a catch-up run'];
        yield 'auto' => ['auto', 'Started automatically'];
        yield 'auto-missing' => ['auto-missing', 'Started automatically'];
        yield 'watch' => ['watch', 'Started automatically after files changed'];
        yield 'bazarr' => ['bazarr', 'Started automatically by a Bazarr download'];
        yield 'sonarr' => ['sonarr', 'Started automatically by a Sonarr import'];
        yield 'radarr' => ['radarr', 'Started automatically by a Radarr import'];
        yield 'lidarr' => ['lidarr', 'Started automatically by a Lidarr import'];
        yield 'script' => ['script', 'Started automatically by a script trigger'];
        yield 'external' => ['external', 'Started automatically by the API'];
        yield 'unknown' => ['webhook', 'Started by Webhook'];
    }

    public function testDelayedTargetsShowTheStartAndFollowUpSummary(): void
    {
        $formatter = new \App\Core\Utils\DateFormatter('iso', 'America/Los_Angeles');
        $row = ['status' => 'queued', 'not_before' => '2026-10-16 22:04:00'];
        self::assertSame('Starts 2026-10-16 at 15:04', TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $formatter));
        $row['target_summary'] = 'Jellyfin: 12 files in 1 title (Scrubs). Read 2 of 6.';
        self::assertSame($row['target_summary'] . ' Starts 2026-10-16 at 15:04', TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $formatter));
        self::assertSame('', TaskMonitorSidePanel::targetDescription(self::job([]), $formatter));
    }

    /**
     * A run that waited for a later start says when it starts only while it waits. Once it runs or
     * has ended, its Target line names the target alone, because the start is over (guest 1304,
     * 2026-12-14, where a running Compress Update Backups still read "Starts at 8:42 PM").
     */
    public function testARunThatStartedNoLongerSaysWhenItStarts(): void
    {
        $formatter = new \App\Core\Utils\DateFormatter('iso', 'America/Los_Angeles');
        $summary = 'Every backup made before an update that is not compressed yet.';
        foreach (['starting', 'running', 'completed', 'completed_with_errors', 'failed', 'canceled'] as $status) {
            $row = ['status' => $status, 'not_before' => '2026-10-16 22:04:00', 'target_summary' => $summary];
            self::assertSame($summary, TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $formatter), $status);
            unset($row['target_summary']);
            self::assertSame('', TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $formatter), $status);
        }
    }

    /**
     * A queued run's start reads in the app's own date format, as the line its log writes does,
     * such as "this run looks again at 9:01 PM", and never as a raw timestamp such as
     * "2026-12-11 21:01:26" (lab guest 1165, 2026-12-11). A start later today names the time alone,
     * and a start on another day its date too.
     */
    public function testAQueuedStartReadsInTheAppsDateFormat(): void
    {
        $local = new \App\Core\Utils\DateFormatter('locale', 'UTC', 'en_US');
        $row = ['status' => 'queued', 'not_before' => '2026-10-16 21:01:26', 'target_summary' => 'Series whose new episode order a media server has not shown yet.'];
        self::assertSame(
            "Series whose new episode order a media server has not shown yet. Starts Oct 16, 2026 at 9:01\u{00A0}PM",
            TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $local),
        );

        $soon = time();
        $row['not_before'] = gmdate('Y-m-d H:i:s', $soon);
        $time = $local->dateAndTime($soon)['time'] ?? '';
        self::assertNotSame('', $time);
        self::assertSame(
            'Series whose new episode order a media server has not shown yet. Starts at ' . $time,
            TaskMonitorSidePanel::targetDescription(self::assertSucceeded(TaskJob::fromRow($row)), $local),
            'A start later today names its time alone, as the log line does.',
        );
    }

    /** A number shows its unit, in the singular where it is 1, and a unit that is a phrase or an abbreviation has one form. */
    public function testANumberShowsItsUnit(): void
    {
        $value = static function (mixed $number, string $unit): string {
            $definition = ['options_schema' => [['key' => 'n', 'type' => 'number', 'label' => 'N', 'unit' => $unit]]];
            $rows = TaskMonitorSidePanel::build(self::job(['n' => $number]), $definition, ['n' => ['value' => $number, 'source' => RunSettingSource::Task]])['groups'][0]['rows'] ?? [];

            return $rows[0]['value'] ?? '';
        };
        self::assertSame(
            ['1 second', '1 second', '2 seconds', '0 seconds', '1.5 seconds', '1 ms', '1 s', '1 chars/s', '0.01 of the runtime', '1 of the episodes', '90%', 'None'],
            [$value(1, 'seconds'), str_replace('1.0', '1', $value('1.0', 'seconds')), $value(2, 'seconds'), $value(0, 'seconds'), $value(1.5, 'seconds'), $value(1, 'ms'), $value(1, 's'), $value(1, 'chars/s'), $value(0.01, 'of the runtime'), $value(1, 'of the episodes'), $value(90, '%'), $value('', 'seconds')],
        );
    }

    /** Every number option of every task has a unit, aside from the ones that hold a row's id. */
    public function testEveryNumberOptionHasAUnit(): void
    {
        $ids = ['undo_of_run', 'library_id', 'rescore_run', 'restored_media_file_id', 'moved_title_pair_id', 'restore_media_file_id', 'restore_copy_id', 'purge_library_id', 'speech_audio_track'];
        $without = [];
        $checked = 0;
        foreach ((new TaskRegistry())->builtIn() as $definition) {
            foreach ([...array_values($definition->getOptionsSchema()), ...$definition->getMasterOptionsSchema()] as $field) {
                if (is_array($field) && ($field['type'] ?? '') === 'number') {
                    ++$checked;
                    if (($field['unit'] ?? '') === '' && !in_array($field['key'] ?? '', $ids, true)) {
                        $without[] = $definition->getLabel() . ': ' . Cast::toString($field['label'] ?? '');
                    }
                }
            }
        }
        self::assertSame([], $without);
        self::assertGreaterThan(100, $checked);
    }

    private const array DEFINITION = [
        'options_schema' => [
            ['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages to keep'],
            ['key' => 'mode', 'type' => 'select', 'label' => 'Mode', 'options' => [['value' => 'fast', 'label' => 'Fast'], ['value' => 'slow', 'label' => 'Slow']]],
            ['key' => 'strip', 'type' => 'checkbox', 'label' => 'Strip tags'],
            ['key' => 'dry_run', 'type' => 'checkbox', 'label' => 'Dry Run', 'group' => MasterOptions::GROUP, 'section' => 'mode'],
            ['key' => 'delay_seconds', 'type' => 'number', 'label' => 'Delay', 'unit' => 's', 'group' => MasterOptions::GROUP, 'section' => 'pacing', 'folded' => true],
            ['key' => 'exclude_paths', 'type' => 'tag-input', 'label' => 'Excluded Paths', 'group' => MasterOptions::GROUP, 'section' => 'filters'],
            ['key' => 'required_title_tags', 'type' => 'tag-input', 'label' => 'Required Title Tags', 'group' => MasterOptions::GROUP, 'section' => 'filters'],
            ['key' => 'required_title_tag_mode', 'type' => 'select', 'label' => 'Required Title Tag Matching', 'group' => MasterOptions::GROUP, 'section' => 'filters', 'options' => ['any', 'all'], 'depends_on' => 'required_title_tags'],
        ],
        'default_options' => ['languages' => ['en'], 'mode' => 'fast'],
    ];

    private const array RECORDED = [
        'languages' => ['value' => ['en'], 'source' => RunSettingSource::Task],
        'mode' => ['value' => 'fast', 'source' => RunSettingSource::Task],
        'strip' => ['value' => false, 'source' => RunSettingSource::Task],
        'dry_run' => ['value' => false, 'source' => RunSettingSource::Settings],
        'delay_seconds' => ['value' => 0, 'source' => RunSettingSource::Settings],
        'exclude_paths' => ['value' => [], 'source' => RunSettingSource::Settings],
        'required_title_tags' => ['value' => [], 'source' => RunSettingSource::Settings],
        'required_title_tag_mode' => ['value' => 'any', 'source' => RunSettingSource::Settings],
    ];

    /**
     * The Run Task panel sends every field. A value equal to the default the run would
     * have had is that default, one equal to the preset came from it, and the rest changed.
     */
    public function testAValueTheJobHoldsIsAChangeOnlyWhenItDiffersFromItsDefault(): void
    {
        $job = self::job([
            'languages' => ['en'], 'mode' => 'slow', 'strip' => '1',
            'dry_run' => '0', 'delay_seconds' => '5',
            'exclude_paths' => [], 'required_title_tags' => [], 'required_title_tag_mode' => 'any',
        ]);

        $panel = TaskMonitorSidePanel::build($job, self::DEFINITION, self::RECORDED, ['mode' => 'slow']);

        self::assertSame([
            'Task Options' => ['Languages to keep' => 'Task default', 'Mode' => 'From the preset', 'Strip tags' => 'Changed for this run'],
            'Run Mode' => ['Dry Run' => 'Default'],
            'Pacing' => ['Delay' => 'Changed for this run'],
        ], self::sources($panel));
        self::assertSame([RunSettingSource::Run, RunSettingSource::Preset], $panel['markers']);
        self::assertSame('Changed for this run. The default is 0 s.', $panel['groups'][2]['rows'][0]['hint']);
        self::assertFalse($panel['groups'][2]['rows'][0]['folded'], 'An option the run changed from its default shows in the open list, Advanced or not.');
    }

    /**
     * An Advanced option folds under More Options while it holds its default, and shows in the open
     * list once the run changed it, whether the run or its preset did, so the panel says what the
     * run did without a click.
     */
    public function testAnAdvancedOptionFoldsOnlyWhileItHoldsItsDefault(): void
    {
        $definition = ['options_schema' => [['key' => 'rename_title_folders', 'type' => 'checkbox', 'label' => 'Rename Title Folders', 'folded' => true]]];
        $recorded = ['rename_title_folders' => ['value' => false, 'source' => RunSettingSource::Task]];
        self::assertTrue(TaskMonitorSidePanel::build(self::job(['rename_title_folders' => false]), $definition, $recorded)['groups'][0]['rows'][0]['folded']);
        self::assertFalse(TaskMonitorSidePanel::build(self::job(['rename_title_folders' => true]), $definition, $recorded)['groups'][0]['rows'][0]['folded']);
        self::assertFalse(TaskMonitorSidePanel::build(self::job(['rename_title_folders' => true]), $definition, $recorded, ['rename_title_folders' => true])['groups'][0]['rows'][0]['folded']);
    }

    /** An empty list, and the field that qualifies it, are left out unless the run changed them. */
    public function testAnEmptyListAndItsQualifierAreLeftOutUnlessChanged(): void
    {
        $recorded = ['exclude_paths' => ['value' => ['/tmp'], 'source' => RunSettingSource::Settings]] + self::RECORDED;
        $job = self::job(['exclude_paths' => [], 'required_title_tags' => [], 'required_title_tag_mode' => 'any']);

        $panel = TaskMonitorSidePanel::build($job, self::DEFINITION, $recorded);

        $filters = self::sources($panel)['File Filters'];
        self::assertSame(['Excluded Paths' => 'Changed for this run'], $filters, 'emptied, so it says None');
        $filterGroups = array_values(array_filter($panel['groups'], static fn(array $group): bool => $group['title'] === 'File Filters'));
        self::assertSame('None', $filterGroups[0]['rows'][0]['value']);
    }

    /**
     * A run older than the record shows the task's defaults for its task options, compares
     * the run options it set with today's defaults, and leaves out the rest.
     */
    public function testARunWithoutARecordFallsBackToTodaysDefaults(): void
    {
        $today = ['dry_run' => ['value' => false, 'source' => RunSettingSource::Settings]];
        $panel = TaskMonitorSidePanel::build(self::job(['dry_run' => false]), self::DEFINITION, [], [], $today);

        self::assertSame([
            'Task Options' => ['Languages to keep' => 'Task default', 'Mode' => 'Task default'],
            'Run Mode' => ['Dry Run' => 'Default'],
        ], self::sources($panel));
        self::assertTrue($panel['unlisted']);
        self::assertSame([], $panel['markers']);
    }

    public function testScanPanelShowsScopeAndAppliedMemoryInsteadOfUnusedOptions(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7, 'task_key' => TaskKeys::scan('scan-and-update'), 'status' => 'running',
            'options_json' => '{"run_all":false,"run_time_limit_seconds":60,"memory_limit_mb":2048,"library_ids":[9]}',
            'target_paths_json' => '["/media"]',
        ]));
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get($job->taskKey);
        self::assertNotNull($definition);
        $panel = TaskMonitorSidePanel::build($job, $definition->toArray(), [
            \App\Tasks\Execution\ScanRunSettings::SCOPE_KEY => ['value' => 'All libraries', 'source' => RunSettingSource::Task],
            \App\Tasks\Execution\ScanRunSettings::MEMORY_KEY => ['value' => 1024, 'source' => RunSettingSource::Task],
            'memory_limit_mb' => ['value' => 2048, 'source' => RunSettingSource::Task],
        ], [], [], 'Selected paths');
        $rows = array_column($panel['groups'][0]['rows'], 'value', 'label');
        self::assertSame(['Library scope' => 'All libraries', 'Worker Memory Limit' => '1024 MB', 'Time Limit Per Run' => '60 seconds'], $rows);
        self::assertStringContainsString('Requested limit: 2048 MB', $panel['groups'][0]['rows'][1]['hint']);
    }

    public function testOlderScanPanelLabelsMemoryAsRequested(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::scan('scan'), 'status' => 'completed']));
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get($job->taskKey);
        self::assertNotNull($definition);
        $panel = TaskMonitorSidePanel::build($job, $definition->toArray(), [], [], [], 'All libraries');
        self::assertSame(['Library scope' => 'All libraries', 'Requested memory limit' => '2048 MB', 'Time Limit Per Run' => 'No Limit'], array_column($panel['groups'][0]['rows'], 'value', 'label'));
    }

    public function testLibraryStatisticsScopeDisplaysAllAndPreservesIndividualIds(): void
    {
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class));
        self::assertNotNull($definition);
        foreach ([0 => 'All', 9 => '9'] as $libraryId => $expected) {
            $job = self::assertSucceeded(TaskJob::fromRow([
                'id' => 7, 'task_key' => TaskKeys::of(UpdateLibraryStatisticsSystemTask::class), 'status' => 'completed',
                'options_json' => json_encode(['library_id' => $libraryId]),
            ]));
            $panel = TaskMonitorSidePanel::build($job, $definition->toArray());
            $rows = array_column($panel['groups'][0]['rows'], 'value', 'label');
            self::assertSame($expected, $rows['Library to Measure']);
        }
    }

    /**
     * A purge's settings read as words: the titles it purges by their name, the titles a person
     * checked as a count rather than thousands of IDs, and no library as None.
     */
    public function testAPurgeShowsItsChoicesAsWordsAndItsCheckedTitlesAsACount(): void
    {
        $references = ReferenceDirectories::index([RowReference::Library->value => [['id' => 1, 'key' => 'movies', 'name' => 'Movies']]]);
        $purge = TaskKeys::of(\App\Tasks\System\PurgeScannedDataSystemTask::class);
        $albums = self::namedRows($references, $purge, ['purge_titles' => 'albums-without-media', 'purge_title_ids' => implode(',', range(1, 6000))]);

        self::assertSame(
            ['None', 'Albums Without Audio or Video', '6,000 titles', 'None'],
            [$albums['Library to Purge']['value'], $albums['Titles to Purge']['value'], $albums['Titles Checked']['value'], $albums['Remove After the Purge']['value']],
        );
        self::assertSame('1 title', self::namedRows($references, $purge, ['purge_titles' => 'empty-titles', 'purge_title_ids' => '7'])['Titles Checked']['value']);
        self::assertSame('Empty Titles', self::namedRows($references, $purge, ['purge_titles' => 'empty-titles'])['Titles to Purge']['value']);

        $library = self::namedRows($references, $purge, ['purge_library_id' => 1, 'then_remove' => 'library', 'remove_key' => 'movies']);
        self::assertSame(['Movies', 'The Library'], [$library['Library to Purge']['value'], $library['Remove After the Purge']['value']]);
        self::assertSame('The Work Folder', self::namedRows($references, $purge, ['purge_path' => '/w', 'then_remove' => 'work-folder'])['Remove After the Purge']['value']);
    }

    /** A run's settings show what an option names, and the default it replaced. */
    public function testARunShowsTheNamesOfItsLibrariesAndConnections(): void
    {
        $references = ReferenceDirectories::index([
            RowReference::Library->value => [['id' => 1, 'key' => 'movies', 'name' => 'Movies'], ['id' => 2, 'key' => 'tv', 'name' => 'TV']],
            RowReference::Connection->value => [['id' => 1, 'key' => 'sonarr', 'name' => 'Sonarr']],
        ]);
        $stats = TaskKeys::of(UpdateLibraryStatisticsSystemTask::class);
        self::assertSame('TV', self::namedRows($references, $stats, ['library_id' => 2])['Library to Measure']['value']);
        self::assertSame('All', self::namedRows($references, $stats, ['library_id' => 0])['Library to Measure']['value']);
        self::assertSame('Removed Library', self::namedRows($references, $stats, ['library_id' => 9])['Library to Measure']['value']);
        self::assertStringContainsString('The default is Movies.', self::namedRows($references, $stats, ['library_id' => 2], ['library_id' => ['value' => 1, 'source' => RunSettingSource::Task]])['Library to Measure']['hint']);
        self::assertSame(['TV', 'Movies'], self::namedRows($references, TaskKeys::scan('scan'), ['library_ids' => ['2', '1']])['Libraries to Cover']['tags']);
        self::assertSame(['Sonarr', 'Removed Connection'], self::namedRows($references, TaskKeys::of(SyncTitleTagsSystemTask::class), ['connection_ids' => ['1', '4']])['Connections to Sync']['tags']);
    }

    /**
     * A Set Episode Order run's Run info names each series by its series title and the order's
     * name, as {@see \App\Web\Repositories\RunInfoRecordNames} reads them, where it showed the
     * stored option, and a run without the names keeps showing what it stored.
     */
    public function testASetEpisodeOrderRunNamesEachSeriesAndItsOrder(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(\App\Tasks\System\SetEpisodeOrderSystemTask::class));
        self::assertNotNull($definition);
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => $definition->getKey(), 'status' => 'completed', 'options_json' => json_encode([
            \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES => ['12=order:tmdbGroup-5b29e5d40e0a265fed0027dd'],
            \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PRESERVE => ['12'],
        ])]));
        $named = array_column(TaskMonitorSidePanel::build($job, $definition->toArray(), recordNames: [
            \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_SERIES => ['Dragon Ball Super: The Movie Database (Sagas)'],
            \App\Tasks\System\SetEpisodeOrderSystemTask::OPTION_PRESERVE => ['Dragon Ball Super'],
        ])['groups'][0]['rows'], null, 'label');
        self::assertSame(['Dragon Ball Super: The Movie Database (Sagas)'], $named['Series and Orders']['tags']);
        self::assertSame(['Dragon Ball Super'], $named['Series to Preserve']['tags']);
        $stored = array_column(TaskMonitorSidePanel::build($job, $definition->toArray())['groups'][0]['rows'], null, 'label');
        self::assertSame(['12=order:tmdbGroup-5b29e5d40e0a265fed0027dd'], $stored['Series and Orders']['tags']);
    }

    /** The names a view is handed keep only lists of names by option key. */
    public function testTheRecordNamesAViewIsHandedAreListsByOptionKey(): void
    {
        self::assertSame(['series' => ['Naruto: TVDB DVD']], TaskMonitorSidePanel::recordNamesOf(['series' => ['Naruto: TVDB DVD'], 'bad' => 'text', 3 => ['x']]));
        self::assertSame([], TaskMonitorSidePanel::recordNamesOf(null));
    }

    /**
     * The task's own rows of a run, by label, with the names of what its options hold.
     *
     * @param array<string, mixed> $options
     * @param array<string, array{value: mixed, source: RunSettingSource}> $recorded
     * @return array<string, array{label: string, value: string, tags: list<string>, source: RunSettingSource, hint: string, folded: bool}>
     */
    private static function namedRows(ReferenceIndex $references, string $taskKey, array $options, array $recorded = []): array
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition);
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => $taskKey, 'status' => 'completed', 'options_json' => json_encode($options)]));

        return array_column(TaskMonitorSidePanel::build($job, $definition->toArray(), $recorded, references: $references)['groups'][0]['rows'], null, 'label');
    }

    /** @param array<string, mixed> $options */
    private static function job(array $options): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'task_key' => 'strip-subtitles',
            'status' => 'completed',
            'options_json' => json_encode($options),
        ]));
    }

    /**
     * Each group's rows as label to source label.
     *
     * @param array{groups: list<array{title: string, rows: list<array{label: string, source: RunSettingSource}>}>} $panel
     * @return array<string, array<string, string>>
     */
    private static function sources(array $panel): array
    {
        $sources = [];
        foreach ($panel['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $sources[$group['title']][$row['label']] = $row['source']->label();
            }
        }
        return $sources;
    }

    public function testScopeAndPresetNamesKeepTheirOrderAndBoundedSize(): void
    {
        $limit = \App\Config\SettingsRegistry::TASK_MONITOR_SCOPE_ENTRIES;
        $paths = array_map(static fn(int $n): string => '/media/Show/' . $n, range(1, $limit + 2));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'inspect', 'target_paths_json' => json_encode($paths), 'preset_names_json' => '["","Evening","Quiet"]']));
        $panel = TaskMonitorSidePanel::build($job, []);
        self::assertSame(['Evening', 'Quiet'], $panel['presets']);
        self::assertCount(2, $panel['scopeFolded']);
        self::assertSame('/media/Show/' . ($limit + 1), $panel['scopeFolded'][0]['path']);
        self::assertSame(0, $panel['scopeUnlisted']);
        self::assertCount($limit, $panel['scope']);
        self::assertSame(['label' => 'Show / 1', 'path' => '/media/Show/1', 'marked' => false], $panel['scope'][0]);
        $empty = TaskMonitorSidePanel::build(self::job([]), []);
        self::assertSame([], $empty['scopeFolded']);
        self::assertSame(0, $empty['scopeUnlisted']);
        self::assertFalse($empty['unlisted']);
        $root = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'inspect', 'target_paths_json' => '["/"]']));
        self::assertSame([['label' => '/', 'path' => '/', 'marked' => false]], TaskMonitorSidePanel::build($root, [])['scope']);
        self::assertSame('Started by Webhook', TaskHistorySearch::startedLabel('webhook'));
    }


    /**
     * A copy of a video that waits in Staged Files is named in the scope by the video's file name and the
     * page, rather than by the name the copy waits under, as `.tmp / .Show - S01E08.101188f8.mkv`.
     */
    public function testACopyThatWaitsInStagedFilesIsNamedByItsVideoInTheScope(): void
    {
        $copy = '/media/Show/Season 01/.tmp/.Show - S01E08.101188f8.mkv';
        $video = '/media/Show/Season 01/Show - S01E08.mkv';
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 4, 'task_key' => 'c0729c4a', 'target_paths_json' => json_encode([$copy])]));

        $before = TaskMonitorSidePanel::build($job, []);
        $after = TaskMonitorSidePanel::build($job, [], copies: \App\Web\Presenters\StagedCopyNames::of([4 => [\App\Core\Utils\PathNormalizer::onDiskKey($copy) => $video]]));

        self::assertSame(['label' => '.tmp / .Show - S01E08.101188f8.mkv', 'path' => $copy, 'marked' => false], $before['scope'][0]);
        self::assertSame($video, $after['scope'][0]['path']);
        self::assertTrue($after['scope'][0]['marked']);
        self::assertSame('Show - S01E08.mkv in Staged Files', \App\Core\Utils\NameMark::plain($after['scope'][0]['label']));
    }
    /**
     * A real run on the files a dry run found lists no folder as its scope, because its targets
     * are the dry run's folders, which it does not walk, and its Target line names the files it takes.
     */
    public function testARealRunOnTheFilesADryRunFoundListsNoFolderAsItsScope(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 8,
            'task_key' => 'inspect',
            'status' => 'completed',
            'target_paths_json' => json_encode(['/media/Show', '/media/Movies']),
            'target_summary' => '5 files that dry run #7 found',
            'options_json' => json_encode([TaskJob::FOUND_BY_DRY_RUN_OPTION => 7]),
        ]));

        $panel = TaskMonitorSidePanel::build($job, []);

        self::assertSame([], $panel['scope']);
        self::assertSame([], $panel['scopeFolded']);
        self::assertSame(0, $panel['scopeUnlisted']);
        self::assertSame([], $job->listedTargetPaths());
        self::assertSame('5 files that dry run #7 found', TaskMonitorSidePanel::targetDescription($job, null));
    }

    public function testScopeListsUpToTheListedLimitAndCountsTheRest(): void
    {
        $listed = \App\Config\SettingsRegistry::TASK_TARGET_PATHS_LISTED;
        $shown = \App\Config\SettingsRegistry::TASK_MONITOR_SCOPE_ENTRIES;
        $paths = array_map(static fn(int $n): string => '/media/Show/' . $n, range(1, $listed + 7));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => 'inspect', 'target_paths_json' => json_encode($paths)]));
        $panel = TaskMonitorSidePanel::build($job, []);
        self::assertCount($shown, $panel['scope']);
        self::assertCount($listed - $shown, $panel['scopeFolded']);
        self::assertSame('/media/Show/' . $listed, $panel['scopeFolded'][$listed - $shown - 1]['path']);
        self::assertSame(7, $panel['scopeUnlisted']);
    }

    public function testDisplayUsesSelectLabelsRequiredFlagsAndNormalizedLists(): void
    {
        $schema = [
            ['key' => 'mode', 'type' => 'select', 'options' => [['value' => 'fast', 'label' => 'Quick'], ['value' => 'raw', 'label' => '']]],
            ['key' => 'required', 'type' => 'checkbox', 'folded' => true, 'required' => true],
            ['key' => 'off', 'type' => 'checkbox'],
            ['key' => 'languages', 'type' => 'tag-input'],
            ['key' => 'text', 'type' => 'text', 'options' => [['value' => 'raw', 'label' => 'Do not use']]],
        ];
        $recorded = [
            'mode' => ['value' => 'raw', 'source' => RunSettingSource::Task],
            'required' => ['value' => false, 'source' => RunSettingSource::Task],
            'off' => ['value' => false, 'source' => RunSettingSource::Task],
            'languages' => ['value' => ['en', 'de'], 'source' => RunSettingSource::Task],
            'text' => ['value' => '', 'source' => RunSettingSource::Task],
        ];
        $panel = TaskMonitorSidePanel::build(self::job(['mode' => ' fast ', 'required' => true, 'languages' => [' de ', '', 'en'], 'text' => ' raw ']), ['options_schema' => $schema], $recorded);
        $rows = array_column($panel['groups'][0]['rows'], null, 'label');
        self::assertSame('Quick', $rows['mode']['value']);
        self::assertSame('Changed for this run. The default is raw.', $rows['mode']['hint']);
        self::assertSame('On', $rows['required']['value']);
        self::assertFalse($rows['required']['folded']);
        self::assertSame('Off', $rows['off']['value']);
        self::assertFalse($rows['off']['folded']);
        self::assertSame(['de', 'en'], $rows['languages']['tags']);
        self::assertSame(RunSettingSource::Task, $rows['languages']['source']);
        self::assertSame('raw', $rows['text']['value']);
        self::assertFalse($panel['unlisted']);
        $other = TaskMonitorSidePanel::build(self::job(['languages' => ['fr']]), ['options_schema' => $schema], $recorded);
        $otherRows = array_column($other['groups'][0]['rows'], null, 'label');
        self::assertSame('Changed for this run. The default is en, de.', $otherRows['languages']['hint']);
    }

    public function testSingleValuesAndListsCompareAsTheSameSetting(): void
    {
        $schema = ['options_schema' => [['key' => 'languages', 'type' => 'tag-input']]];
        foreach ([[['en'], 'en'], ['en', ['en']], [['en', 'de'], ['de', 'en']]] as [$value, $default]) {
            $panel = TaskMonitorSidePanel::build(self::job(['languages' => $value]), $schema, ['languages' => ['value' => $default, 'source' => RunSettingSource::Task]]);
            self::assertSame(RunSettingSource::Task, $panel['groups'][0]['rows'][0]['source']);
        }
    }

    public function testRecordedDurationsHaveMinuteAndHourBoundaries(): void
    {
        foreach ([0 => '0s', 59 => '59s', 60 => '1m 0s', 3599 => '59m 59s', 3600 => '1h 00m', 3660 => '1h 01m'] as $seconds => $expected) {
            $start = \App\Core\Utils\DbClock::parse('2026-10-01 00:00:00');
            self::assertNotNull($start);
            $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'started_at' => '2026-10-01 00:00:00', 'finished_at' => \App\Core\Utils\DbClock::fromTimestamp($start + $seconds)]));
            self::assertSame($expected, TaskMonitorSidePanel::durationLabel($job));
        }
        self::assertSame('—', TaskMonitorSidePanel::durationLabel(self::job([])));
    }
}
