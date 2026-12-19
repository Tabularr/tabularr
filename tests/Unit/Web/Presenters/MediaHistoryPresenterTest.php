<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\NameMark;
use App\Library\Files\DeleteReason;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyRevert;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\GrowthMeasures;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Tasks\TaskKeys;

final class MediaHistoryPresenterTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private MediaHistoryPresenter $presenter;
    private Config $config;
    private DateFormatterFactory $dateFormatterFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $byteFormatter = new ByteFormatter();
        // Config mock returns each setting's registry default, so the factory produces a
        // formatter in the production default mode (relative, UTC). DateFormatterFactory
        // reads through the registry-backed Config::settingString() wrapper now.
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            // general.timezone's registry default is now "Automatic", which resolves to
            // whatever zone the machine running the suite is in. So taking it from the
            // registry here would make these rendered dates vary by developer box. Pin it.
            static fn(string $key): string => $key === 'general.timezone'
                ? 'UTC'
                : \App\Config\SettingsRegistry::defaultFor($key),
        );
        $dateFormatterFactory = new DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings());
        $this->config = $config;
        $this->dateFormatterFactory = $dateFormatterFactory;
        $this->presenter = $this->presenterWith(FixedWritePolicy::readAndWrite());
    }

    /** The same presenter the suite uses, over one chosen library-access answer. */
    private function presenterWith(WritePolicy $writePolicy, ?TrackPropertyReverter $reverter = null): MediaHistoryPresenter
    {
        $byteFormatter = new ByteFormatter();

        return new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            $byteFormatter,
            new TaskRegistry(),
            $this->dateFormatterFactory,
            new TrashSourceResolver(self::createStub(LoggerInterface::class), \Tests\Support\TrashLocationsFactory::forConfig($this->config)),
            $writePolicy,
            $reverter ?? self::noTrackReverts(),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    /**
     * A restore writes the file back into its library, so it is refused where every other
     * write is, and the timeline says which reason it was.
     *
     * The control is described and disabled rather than dropped, which is the shape this
     * view already uses for a version whose bytes are gone. A reader looking for a version
     * that is not coming back has to be told what stands in the way.
     */
    public function testRestoreIsRefusedWhileTheLibraryIsReadOnly(): void
    {
        $payload = [
            'selected_media_file_id' => 2,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2024-01-01 00:00:00', 'created_at' => '2024-01-01 00:00:00', 'deleted_reason' => null, 'file_path' => '/library/show/a.mkv'],
                ['id' => 2, 'deleted_at' => '2024-02-01 00:00:00', 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2024-01-15 00:00:00', 'created_at' => '2024-01-15 00:00:00', 'deleted_reason' => DeleteReason::PROCESSED, 'file_path' => '/library/show/a.mkv', 'trashed_path' => '/trash/a.mkv'],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenterWith(FixedWritePolicy::globallyReadOnly())->buildFileHistoryViewModel($payload);

        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];
        self::assertTrue($rows[1]['show_restore'], 'the control stays, so the reason has somewhere to live');
        self::assertFalse($rows[1]['can_restore']);
        $title = $rows[1]['restore_title'];
        self::assertIsString($title);
        self::assertStringContainsString(NameMark::fromStars('*Library Access* is read only'), $title);
    }

    /** The same version, with the app allowed to write, offers the restore. */
    public function testRestoreIsOfferedWhileTheLibraryIsWritable(): void
    {
        $payload = [
            'selected_media_file_id' => 2,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2024-01-01 00:00:00', 'created_at' => '2024-01-01 00:00:00', 'deleted_reason' => null, 'file_path' => '/library/show/a.mkv'],
                ['id' => 2, 'deleted_at' => '2024-02-01 00:00:00', 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2024-01-15 00:00:00', 'created_at' => '2024-01-15 00:00:00', 'deleted_reason' => DeleteReason::PROCESSED, 'file_path' => '/library/show/a.mkv', 'trashed_path' => '/trash/a.mkv'],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);

        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];
        $title = $rows[1]['restore_title'];
        self::assertIsString($title);
        self::assertStringNotContainsString('read only', $title);
    }

    public function testAnUpgradeReplacementOffersItsRecordedTrashCopyForRestore(): void
    {
        $trash = $this->createTemporaryFile('upgrade-restore', 'episode.mkv.trashed');
        try {
            $view = $this->presenter->buildFileHistoryViewModel([
                'selected_media_file_id' => 2, 'scope_path' => '/library/show', 'media_item_id' => 42,
                'files' => [[
                    'id' => 2, 'deleted_at' => '2026-10-25 08:00:00', 'deleted_reason' => DeleteReason::MEDIA_MANAGER_UPGRADED,
                    'filename' => 'Episode.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => '2026-10-25 07:00:00',
                    'created_at' => '2026-10-25 07:00:00', 'file_path' => '/library/show/Episode.mkv', 'trashed_path' => $trash,
                ]],
                'task_rows' => [],
            ]);
            self::assertIsArray($view['history_rows']);
            self::assertIsArray($view['history_rows'][0]);
            self::assertTrue($view['history_rows'][0]['show_restore']);
            self::assertTrue($view['history_rows'][0]['can_restore']);
        } finally {
            unlink($trash);
        }
    }

    public function testATaskThatRewroteASubtitleWhoseOriginalIsKeptCarriesCompare(): void
    {
        $trash = $this->createTemporaryFile('compare-history', 'Episode.en.ORIGINAL.srt');
        try {
            $rows = $this->subtitleHistory($trash, DeleteReason::PROCESSED, withTask: true);

            self::assertSame(0, $rows[1]['compare_after'], 'A task row carries the Compare, not the version it replaced.');
            /** @var list<array<string, mixed>> $tasks */
            $tasks = $rows[0]['tasks'];
            self::assertSame(1, $tasks[0]['compare_before']);
            self::assertSame('Compare v1 with v2', $tasks[0]['compare_title']);
        } finally {
            unlink($trash);
        }
    }

    public function testNoCompareOnceTheOriginalLeftTheTrash(): void
    {
        $rows = $this->subtitleHistory('/gone/Episode.en.ORIGINAL.srt', DeleteReason::PROCESSED, withTask: true);

        /** @var list<array<string, mixed>> $tasks */
        $tasks = $rows[0]['tasks'];
        self::assertArrayNotHasKey('compare_before', $tasks[0]);
    }

    public function testAVideoComparesFromItsCopyInTheTrash(): void
    {
        $trash = $this->createTemporaryFile('compare-history', 'Episode.mkv.trashed');
        try {
            $rows = $this->subtitleHistory($trash, DeleteReason::PROCESSED, withTask: true, extension: 'mkv');

            /** @var list<array<string, mixed>> $tasks */
            $tasks = $rows[0]['tasks'];
            self::assertSame(1, $tasks[0]['compare_before']);
        } finally {
            unlink($trash);
        }
    }

    public function testAVideoWhoseCopyLeftTheTrashComparesFromItsSnapshotAndNotWithoutOne(): void
    {
        $gone = sys_get_temp_dir() . '/no-such-copy-' . bin2hex(random_bytes(4)) . '.mkv.trashed';

        /** @var list<array<string, mixed>> $kept */
        $kept = $this->subtitleHistory($gone, DeleteReason::PROCESSED, withTask: true, extension: 'mkv', hasSnapshot: true)[0]['tasks'];
        self::assertSame(1, $kept[0]['compare_before']);

        /** @var list<array<string, mixed>> $lost */
        $lost = $this->subtitleHistory($gone, DeleteReason::PROCESSED, withTask: true, extension: 'mkv')[0]['tasks'];
        self::assertArrayNotHasKey('compare_before', $lost[0], 'With neither a copy nor a snapshot nothing can be read.');

        /** @var list<array<string, mixed>> $subtitle */
        $subtitle = $this->subtitleHistory($gone, DeleteReason::PROCESSED, withTask: true, hasSnapshot: true)[0]['tasks'];
        self::assertArrayNotHasKey('compare_before', $subtitle[0], 'A subtitle keeps no snapshot, so it needs its copy.');
    }

    public function testASplitCarriesCompareOnTheOriginalOpeningItsFirstPart(): void
    {
        $trash = $this->createTemporaryFile('compare-history', 'Episodes.mkv.trashed');
        try {
            $view = $this->presenter->buildFileHistoryViewModel([
                'selected_media_file_id' => 1, 'scope_path' => '/library/show', 'media_item_id' => 42,
                'files' => [
                    ['id' => 1, 'deleted_at' => '2026-11-01 09:15:00', 'deleted_reason' => DeleteReason::TRASHED, 'filename' => 'Episodes.mkv', 'file_extension' => 'mkv', 'file_size' => 2000, 'file_mtime' => '2026-11-01 09:12:00', 'created_at' => '2026-11-01 09:12:00', 'file_path' => '/library/show/Episodes.mkv', 'trashed_path' => $trash],
                ],
                'task_rows' => [
                    ['media_file_id' => 1, 'new_media_file_id' => 0, 'first_output_id' => 7, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'task_job_id' => 500, 'result_status' => 'success', 'created_at' => '2026-11-01 09:15:00', 'task_file_history_id' => 11, 'task_job_status' => 'completed'],
                ],
            ]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $view['history_rows'];
            /** @var list<array<string, mixed>> $tasks */
            $tasks = $rows[0]['tasks'];

            self::assertSame(1, $tasks[0]['compare_before']);
            self::assertSame(7, $tasks[0]['compare_after']);
            self::assertSame('Compare v1 with its parts', $tasks[0]['compare_title']);
        } finally {
            unlink($trash);
        }
    }

    /** Restoring a split's original sends its parts and their subtitle files to the trash, as the Trash page says. */
    public function testASplitsOriginalSaysWhatItsRestoreDoesToItsParts(): void
    {
        $trash = $this->createTemporaryFile('split-history', 'Episodes.mkv.trashed');
        try {
            $view = $this->presenter->buildFileHistoryViewModel([
                'selected_media_file_id' => 1, 'scope_path' => '/library/show', 'media_item_id' => 42,
                'files' => [
                    ['id' => 1, 'deleted_at' => '2026-11-01 09:15:00', 'deleted_reason' => DeleteReason::TRASHED, 'filename' => 'Episodes.mkv', 'file_extension' => 'mkv', 'file_size' => 2000, 'file_mtime' => '2026-11-01 09:12:00', 'created_at' => '2026-11-01 09:12:00', 'file_path' => '/library/show/Episodes.mkv', 'trashed_path' => $trash],
                ],
                'task_rows' => [
                    ['media_file_id' => 1, 'new_media_file_id' => 0, 'first_output_id' => 7, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'task_job_id' => 500, 'result_status' => 'success', 'created_at' => '2026-11-01 09:15:00', 'task_file_history_id' => 11, 'task_job_status' => 'completed'],
                ],
            ]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $view['history_rows'];

            self::assertSame(
                'This file goes back to its old path. Its parts and the subtitle files, NFO files, and thumbnails named for them move to the trash, and its own subtitle files, NFO file, and thumbnail come back. Any other file at that path moves to the trash too. Your media managers and media servers are told.',
                $rows[0]['restore_detail'],
            );
        } finally {
            unlink($trash);
        }
    }

    public function testAVersionReplacedOutsideTheAppCarriesCompareAgainstTheNextVersion(): void
    {
        $trash = $this->createTemporaryFile('compare-history', 'Episode.en.srt.trashed');
        try {
            $rows = $this->subtitleHistory($trash, DeleteReason::CHANGED, withTask: false);

            self::assertSame(0, $rows[0]['compare_after'], 'The live version has nothing newer.');
            self::assertSame(2, $rows[1]['compare_after']);
            self::assertSame('Compare v1 with v2', $rows[1]['compare_title']);
        } finally {
            unlink($trash);
        }
    }

    /**
     * A live subtitle, id 2, and the version it replaced, id 1, kept at `$trashedPath`, and with
     * a MediaInfo snapshot when `$hasSnapshot`.
     *
     * @return list<array<string, mixed>>
     */
    private function subtitleHistory(string $trashedPath, string $reason, bool $withTask, string $extension = 'srt', bool $hasSnapshot = false): array
    {
        $view = $this->presenter->buildFileHistoryViewModel([
            'selected_media_file_id' => 2, 'scope_path' => '/library/show', 'media_item_id' => 42,
            'files' => [
                ['id' => 2, 'deleted_at' => null, 'deleted_reason' => null, 'filename' => 'Episode.en.' . $extension, 'file_extension' => $extension, 'file_size' => 70, 'file_mtime' => '2026-11-03 14:02:00', 'created_at' => '2026-11-03 14:02:00', 'file_path' => '/library/show/Episode.en.' . $extension],
                ['id' => 1, 'deleted_at' => '2026-11-03 14:02:00', 'deleted_reason' => $reason, 'filename' => 'Episode.en.' . $extension, 'file_extension' => $extension, 'file_size' => 71, 'file_mtime' => '2026-11-01 10:00:00', 'created_at' => '2026-11-01 10:00:00', 'file_path' => '/library/show/Episode.en.' . $extension, 'trashed_path' => $trashedPath, 'has_snapshot' => $hasSnapshot],
            ],
            'task_rows' => $withTask ? [
                ['media_file_id' => 1, 'new_media_file_id' => 2, 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'task_job_id' => 36912, 'result_status' => 'success', 'created_at' => '2026-11-03 14:02:00', 'task_file_history_id' => 9, 'task_job_status' => 'completed'],
            ] : [],
        ]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $view['history_rows'];

        return $rows;
    }

    public function testFolderViewModelComputesBucketDeltas(): void
    {
        $payload = [
            'granularity' => 'week',
            'buckets'     => [
                ['total_size_bytes' => 1024, 'file_count' => 1, 'start_at_ts' => 1_700_000_000, 'end_at_ts' => 1_700_600_000],
                ['total_size_bytes' => 3072, 'file_count' => 2, 'start_at_ts' => 1_700_600_000, 'end_at_ts' => 1_701_200_000],
                ['total_size_bytes' => 2048, 'file_count' => 2, 'start_at_ts' => 1_701_200_000, 'end_at_ts' => 1_701_800_000],
            ],
        ];

        $vm = $this->presenter->buildFolderHistoryViewModel($payload, '/library/show', 'week');

        self::assertSame(3, $vm['bucket_count']);
        /** @var list<array<string, mixed>> $buckets */
        $buckets = $vm['buckets'];

        // Reversed: newest bucket first to shrank by 1024 bytes from previous.
        self::assertSame('▼ 1.00 KB', $buckets[0]['change_label']);
        self::assertSame(BadgeTone::Danger->value, $buckets[0]['change_tone']);

        // Middle bucket grew by 2048 bytes to up arrow.
        self::assertSame('▲ 2.00 KB', $buckets[1]['change_label']);
        self::assertSame(BadgeTone::Success->value, $buckets[1]['change_tone']);

        // Oldest bucket: no previous to neutral, em dash.
        self::assertSame('—', $buckets[2]['change_label']);
        self::assertSame(BadgeTone::Neutral->value, $buckets[2]['change_tone']);

        self::assertIsString($vm['charts_html']);
        self::assertSame(3, substr_count($vm['charts_html'], 'data-growth-chart="'));
        self::assertStringContainsString('data-growth-chart="titles" hidden', $vm['charts_html']);
        self::assertStringContainsString('data-growth-chart="size">', $vm['charts_html'], 'The chart opens on Storage.');
        self::assertSame(['titles' => 'Titles', 'files' => 'Files', 'size' => 'Storage'], $vm['measure_names']);
    }

    public function testFolderViewModelShowsAddedAndRemovedAndComparesTheFirstBucketWithTheBaseline(): void
    {
        $payload = [
            'granularity' => 'week',
            'baseline'    => ['file_count' => 2, 'total_size_bytes' => 4096],
            'buckets'     => [
                ['total_size_bytes' => 5120, 'file_count' => 2, 'start_at_ts' => 1_700_000_000, 'end_at_ts' => 1_700_600_000, 'added_files' => 1, 'added_bytes' => 3072, 'removed_files' => 1, 'removed_bytes' => 2048],
                ['total_size_bytes' => 5120, 'file_count' => 2, 'start_at_ts' => 1_700_600_000, 'end_at_ts' => 1_701_200_000, 'added_files' => 0, 'added_bytes' => 0, 'removed_files' => 0, 'removed_bytes' => 0],
            ],
        ];

        $vm = $this->presenter->buildFolderHistoryViewModel($payload, '/library/show', 'week');
        /** @var list<array<string, mixed>> $buckets */
        $buckets = $vm['buckets'];

        // Newest first. A quiet week reads as dashes in both columns.
        self::assertSame(['—', '', '—', ''], [$buckets[0]['added_label'], $buckets[0]['added_title'], $buckets[0]['removed_label'], $buckets[0]['removed_title']]);

        // The first week compares with the baseline: 3 KB arrived, 2 KB left, net 1 KB.
        self::assertSame('3.00 KB', $buckets[1]['added_label']);
        self::assertSame('1 file added', $buckets[1]['added_title']);
        self::assertSame('2.00 KB', $buckets[1]['removed_label']);
        self::assertSame('1 file removed', $buckets[1]['removed_title']);
        self::assertSame('▲ 1.00 KB', $buckets[1]['change_label']);
        self::assertSame('+25.0%', $buckets[1]['change_percent_label']);
        // Each measure's point says what arrived and left in that measure.
        self::assertIsString($vm['charts_html']);
        self::assertStringContainsString(': 5.00 KB, 3.00 KB added, 2.00 KB removed"', $vm['charts_html']);
        self::assertStringContainsString(': 2 files, 1 added, 1 removed"', $vm['charts_html']);
    }

    public function testFolderViewModelDashesTheFirstBucketOfAFoldersWholeHistory(): void
    {
        $payload = [
            'granularity' => 'year',
            'baseline'    => null,
            'buckets'     => [
                ['total_size_bytes' => 4096, 'file_count' => 2, 'start_at_ts' => 1_700_000_000, 'end_at_ts' => 1_700_600_000, 'added_files' => 2, 'added_bytes' => 4096, 'removed_files' => 0, 'removed_bytes' => 0],
            ],
        ];

        $vm = $this->presenter->buildFolderHistoryViewModel($payload, '/library/show', 'year');
        /** @var list<array<string, mixed>> $buckets */
        $buckets = $vm['buckets'];

        self::assertSame(['—', '—', '—', '—'], [$buckets[0]['added_label'], $buckets[0]['removed_label'], $buckets[0]['change_label'], $buckets[0]['change_percent_label']]);
    }

    public function testFolderViewModelChartsTitlesByTheLibrarysNoun(): void
    {
        $payload = [
            'granularity' => 'week',
            'buckets'     => [
                ['title_count' => 4, 'total_size_bytes' => 1024, 'file_count' => 9, 'start_at_ts' => 1_700_000_000, 'end_at_ts' => 1_700_600_000],
                ['title_count' => 6, 'total_size_bytes' => 2048, 'file_count' => 12, 'start_at_ts' => 1_700_600_000, 'end_at_ts' => 1_701_200_000],
            ],
        ];

        $vm = $this->presenter->buildFolderHistoryViewModel($payload, '/library/music', 'week', GrowthMeasures::ALBUMS);

        self::assertSame(['titles' => 'Albums', 'files' => 'Files', 'size' => 'Storage'], $vm['measure_names']);
        self::assertIsString($vm['charts_html']);
        self::assertStringContainsString('<b>6 albums</b>', $vm['charts_html']);
        self::assertStringContainsString('<b>12 files</b>', $vm['charts_html']);
    }

    public function testFolderViewModelDropsBucketsMissingTimestamps(): void
    {
        $payload = [
            'granularity' => 'month',
            'buckets'     => [
                ['total_size_bytes' => 1024, 'file_count' => 1], // no start/end ts to filtered out
                ['total_size_bytes' => 2048, 'file_count' => 1, 'start_at_ts' => 1_700_000_000, 'end_at_ts' => 1_700_600_000],
            ],
        ];

        $vm = $this->presenter->buildFolderHistoryViewModel($payload, '/library', 'month');

        self::assertSame(1, $vm['bucket_count']);
    }

    public function testFolderViewModelOffersBothDateBasesWithThePayloadsActive(): void
    {
        $vm = $this->presenter->buildFolderHistoryViewModel(['granularity' => 'week', 'basis' => 'found', 'buckets' => []], '/library', 'week');
        self::assertSame('found', $vm['basis']);
        $options = $vm['basis_options'];
        self::assertIsArray($options);
        self::assertSame(['file', 'found'], array_column($options, 'value'));
        self::assertSame(['File Date', 'Date Found'], array_column($options, 'label'));

        $vm = $this->presenter->buildFolderHistoryViewModel(['granularity' => 'week', 'buckets' => []], '/library', 'week');
        self::assertSame('file', $vm['basis'], 'A payload without a basis is charted by file date.');
    }

    public function testEmptyFolderHistoryHasEmptyMessage(): void
    {
        $vm = $this->presenter->buildFolderHistoryViewModel(
            ['granularity' => 'week', 'buckets' => []],
            '/library',
            'week',
        );

        self::assertSame(0, $vm['bucket_count']);
        self::assertSame('', $vm['charts_html']);
        self::assertNotSame('', $vm['empty_message']);
    }

    public function testFileHistoryViewModelMarksLiveAndDeletedRows(): void
    {
        $payload = [
            'selected_media_file_id' => 5,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2024-01-01 00:00:00', 'created_at' => '2024-01-01 00:00:00', 'deleted_reason' => null],
                ['id' => 2, 'deleted_at' => '2024-02-01 00:00:00', 'filename' => 'b.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2024-01-15 00:00:00', 'created_at' => '2024-01-15 00:00:00', 'deleted_reason' => 'replaced'],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);

        self::assertSame(2, $vm['file_count']);
        self::assertTrue($vm['has_history']);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];
        self::assertTrue($rows[0]['is_live']);
        self::assertFalse($rows[1]['is_live']);
        self::assertSame('2.00 KB', $rows[0]['file_size_label']);
        self::assertSame('replaced', $rows[1]['deleted_reason']);
    }

    public function testTaskIsAttributedToTheVersionItProducedNotTheInputItConsumed(): void
    {
        // A task ran on the old file (id 1) and produced the live file (id 2),
        // recorded as new_media_file_id. The old input sorts to the bottom by
        // file_mtime; the task must surface on the live version it created. Not
        // stranded on the superseded bottom row.
        $payload = [
            'selected_media_file_id' => 2,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 2, 'deleted_at' => null, 'filename' => 'new.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-08 00:39:00', 'created_at' => '2026-07-08 00:39:00', 'deleted_reason' => null],
                ['id' => 1, 'deleted_at' => '2026-07-08 02:35:00', 'filename' => 'old.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-06-05 14:01:00', 'created_at' => '2026-06-05 14:01:00', 'deleted_reason' => 'moved'],
            ],
            'task_rows'              => [
                ['media_file_id' => 1, 'new_media_file_id' => 2, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'task_job_id' => 18431, 'result_status' => 'success', 'created_at' => '2026-07-08 02:35:00', 'task_file_history_id' => 9, 'task_job_status' => 'completed'],
            ],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        // Row 0 is the live version (id 2). The task it produced belongs here.
        self::assertSame(2, $rows[0]['id']);
        self::assertSame(1, $rows[0]['task_count']);
        /** @var list<array<string, mixed>> $liveTasks */
        $liveTasks = $rows[0]['tasks'];
        // Resolved from the registered definition.
        self::assertSame('Remove Subtitles in Other Languages', $liveTasks[0]['task_label']);

        // The consumed input (id 1) no longer carries the task.
        self::assertSame(1, $rows[1]['id']);
        self::assertSame(0, $rows[1]['task_count']);
    }

    public function testTaskFallsBackToInputWhenProducedVersionIsAbsentOrInPlace(): void
    {
        // new_media_file_id 0 (in-place edit) and a produced id outside the
        // displayed set both fall back to the input media_file_id.
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-08 00:00:00', 'created_at' => '2026-07-08 00:00:00', 'deleted_reason' => null],
            ],
            'task_rows'              => [
                ['media_file_id' => 1, 'new_media_file_id' => 0, 'task_key' => TaskKeys::of(CleanSubtitleFiles::class), 'task_job_id' => 1, 'result_status' => 'success', 'created_at' => '2026-07-08 01:00:00', 'task_file_history_id' => 1, 'task_job_status' => 'completed'],
                ['media_file_id' => 1, 'new_media_file_id' => 999, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 2, 'result_status' => 'success', 'created_at' => '2026-07-08 02:00:00', 'task_file_history_id' => 2, 'task_job_status' => 'completed'],
            ],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame(1, $rows[0]['id']);
        self::assertSame(2, $rows[0]['task_count'], 'Both tasks fall back to the input version.');
    }

    public function testHistoryTaskViewModelResolvesDefinitionIconLabelAndCategory(): void
    {
        // A registered task resolves its real label, icon (with a style prefix),
        // description and category.
        $named = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 18314, 'result_status' => 'success',
            'created_at' => '2026-07-06 20:04', 'task_file_history_id' => 1, 'media_file_id' => 5, 'task_job_status' => 'completed',
        ]);
        self::assertSame('Convert to MKV', $named['task_label']);
        self::assertSame('fa-solid fa-box', $named['task_icon']);
        self::assertSame('convert', $named['task_category']);
        self::assertNotSame('', $named['task_description']);
        self::assertSame('success', $named['result_status']);
        // The view formats a task dot's time the way it formats a version dot's.
        self::assertArrayHasKey('created_at_raw', $named);
        self::assertIsString($named['created_at_raw']);
        self::assertNotSame('', $named['created_at_raw']);
    }

    public function testHistoryTaskViewModelShowsAnUnknownKeyAndFallsBackToJob(): void
    {
        // An unregistered key shows itself and gets the generic bolt icon.
        $legacy = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => 'ffffff02', 'task_job_id' => 18314, 'result_status' => 'success',
            'created_at' => '2026-07-06 20:04', 'task_file_history_id' => 1, 'media_file_id' => 5, 'task_job_status' => 'completed',
        ]);
        self::assertSame('ffffff02', $legacy['task_label']);
        self::assertSame('fa-solid fa-bolt', $legacy['task_icon']);
        self::assertSame('', $legacy['task_category']);

        // No task name but a job id to "Job #N" instead of the literal "Unknown task".
        $unnamed = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => '', 'task_job_id' => 42, 'result_status' => '',
            'created_at' => '', 'task_file_history_id' => 2, 'media_file_id' => 5, 'task_job_status' => '',
        ]);
        self::assertSame('Job #42', $unnamed['task_label']);
        self::assertSame('unknown', $unnamed['result_status']);
    }

    /**
     * A task's per-file result resolves to a human word and a "no impact" flag.
     * The flag drives the "Skipped" toggle (no-impact rows are hidden by
     * default) and the word keeps a dimmed row from being an unexplained blank.
     */
    #[DataProvider('taskDispositionProvider')]
    public function testHistoryTaskViewModelResolvesResultLabelAndNoImpact(string $status, string $expectedLabel, bool $expectedNoImpact): void
    {
        $vm = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 1, 'result_status' => $status,
            'created_at' => '2026-07-06 20:04', 'task_file_history_id' => 1, 'media_file_id' => 5, 'task_job_status' => 'completed',
        ]);

        self::assertSame($expectedLabel, $vm['result_label']);
        self::assertSame($expectedNoImpact, $vm['is_no_impact']);
    }

    /**
     * Every token each arm lists, not one per arm.
     *
     * The dispatch groups synonyms. `'failed', 'error', 'errored'` on one arm, five
     * spellings of "no change" on another. Because they arrive from different producers:
     * the engine writes `evaluated`, older rows carry `no-op`, webhook adapters carry
     * `noop`. A synonym silently dropped from its arm falls to the default, which
     * captions the row `Ucfirst($token)` and leaves `no_impact` false, so a row that
     * should be hidden behind the "Skipped" toggle stays on screen wearing a word nobody
     * chose. Testing one token per arm cannot see that; the arm still matches.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function taskDispositionProvider(): array
    {
        return [
            'success stays visible'    => ['success', 'Changed', false],
            'succeeded stays visible'  => ['succeeded', 'Changed', false],
            'changed stays visible'    => ['changed', 'Changed', false],
            'failed stays visible'     => ['failed', 'Failed', false],
            'error stays visible'      => ['error', 'Failed', false],
            'errored stays visible'    => ['errored', 'Failed', false],
            'running stays visible'    => ['running', 'Processing', false],
            'processing stays visible' => ['processing', 'Processing', false],
            'starting stays visible'   => ['starting', 'Processing', false],
            'found stays visible'      => ['found', 'Found', false],
            'matched stays visible'    => ['matched', 'Found', false],
            'evaluated is no-impact'   => ['evaluated', 'No Change', true],
            'skipped is no-impact'     => ['skipped', 'Skipped', true],
            'unchanged is no-impact'   => ['unchanged', 'No Change', true],
            'no-op is no-impact'       => ['no-op', 'No Change', true],
            'noop is no-impact'        => ['noop', 'No Change', true],
            'no_op is no-impact'       => ['no_op', 'No Change', true],
            'completed is no-impact'   => ['completed', 'Completed', true],
            'queued is no-impact'      => ['queued', 'Queued', true],
            // Metadata-change events land in this same column via media_file_events.
            // They must read as their own effect and stay VISIBLE: the task did the
            // thing it exists to do, and the default branch would otherwise caption
            // them with the raw storage token ("Servarr_tag_added").
            'tag added is a change'    => ['media_manager_tag_added', 'Media manager tag added', false],
            'tag removed is a change'  => ['media_manager_tag_removed', 'Media manager tag removed', false],
            'field update is a change' => ['media_manager_field_updated', 'Media manager field updated', false],
            'sidecar is a change'      => ['sidecar_written', 'Sidecar written', false],
            // A hand restore is recorded with this status and no task id; the label for
            // it is its own, not the generic "Changed" the successor branch would give.
            'restored names itself'    => ['restored', 'Restored', false],
            // The status is normalized before it is matched, so the casing and padding a
            // producer happens to write cannot decide which arm a row lands on.
            'padding is trimmed'       => ['  skipped  ', 'Skipped', true],
            'casing is folded'         => ['FAILED', 'Failed', false],
            // The silent default: an unrecognized token is shown as a word rather than
            // dropped, and stays visible because nothing has established it is harmless.
            'unknown token is shown'   => ['reticulated', 'Reticulated', false],
        ];
    }

    /**
     * `job_files.status` is an ItemResolution ("did the task's logic run?"), not an
     * effect. A row that resolved `evaluated` AND produced a successor did change
     * the file. Reading the resolution alone captioned the very task that replaced
     * a version with "No change" and hid it behind the "Skipped" toggle, leaving the
     * "Replaced" pill above it with nothing explaining who did it.
     */
    public function testEvaluatedRowThatProducedASuccessorReadsAsChangedAndStaysVisible(): void
    {
        $vm = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'task_job_id' => 22622, 'result_status' => 'evaluated',
            'created_at' => '2026-07-25 16:44:02', 'task_file_history_id' => 1,
            'media_file_id' => 1119554, 'new_media_file_id' => 1119555, 'task_job_status' => 'completed',
        ]);

        self::assertSame('Changed', $vm['result_label']);
        self::assertFalse($vm['is_no_impact']);
        self::assertSame('history-task-row--changed', $vm['status_class']);
        // The raw storage value is preserved for the Details/tooltip surfaces.
        self::assertSame('evaluated', $vm['result_status']);
    }

    /**
     * A produced successor is a change signal, not an override for the run's own
     * fate: a job that wrote an output and then failed is still "Failed".
     */
    public function testFailureOutranksTheProducedSuccessorSignal(): void
    {
        $vm = $this->presenter->buildHistoryTaskViewModel([
            'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 1, 'result_status' => 'failed',
            'created_at' => '2026-07-06 20:04', 'task_file_history_id' => 1,
            'media_file_id' => 5, 'new_media_file_id' => 6, 'task_job_status' => 'completed',
        ]);

        self::assertSame('Failed', $vm['result_label']);
        self::assertSame('history-task-row--failed', $vm['status_class']);
    }

    public function testFileHistoryViewModelFlagsPresenceOfNoImpactTasks(): void
    {
        // A version with only an 'evaluated' task to the header must offer the
        // "Skipped" toggle. A version with only a 'success' task to it must not.
        $base = static fn(string $status): array => [
            'selected_media_file_id' => 1,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-08 00:00:00', 'created_at' => '2026-07-08 00:00:00', 'deleted_reason' => null],
            ],
            'task_rows'              => [
                ['media_file_id' => 1, 'new_media_file_id' => 0, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 1, 'result_status' => $status, 'created_at' => '2026-07-08 01:00:00', 'task_file_history_id' => 1, 'task_job_status' => 'completed'],
            ],
        ];

        self::assertTrue($this->presenter->buildFileHistoryViewModel($base('evaluated'))['has_no_impact_tasks']);
        self::assertFalse($this->presenter->buildFileHistoryViewModel($base('success'))['has_no_impact_tasks']);
    }

    /**
     * The superseded version names the task that superseded it. That task renders
     * as a dot on the version it PRODUCED, so without this attribution the
     * superseded row states a bare fate with nothing beside it answering "who?".
     */
    public function testSupersededVersionNamesTheTaskThatReplacedIt(): void
    {
        $payload = [
            'selected_media_file_id' => 1119555,
            'scope_path'             => '/library/show',
            'media_item_id'          => 451925,
            'files'                  => [
                ['id' => 1119555, 'deleted_at' => null, 'filename' => 'new.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-25 17:00:00', 'created_at' => '2026-07-25 16:44:02', 'deleted_reason' => null],
                ['id' => 1119554, 'deleted_at' => '2026-07-25 16:44:02', 'filename' => 'old.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2026-07-25 16:00:00', 'created_at' => '2026-07-25 16:44:02', 'deleted_reason' => 'processed'],
            ],
            'task_rows'              => [
                ['media_file_id' => 1119554, 'new_media_file_id' => 1119555, 'task_key' => TaskKeys::of(RemoveNonEnglishSubtitles::class), 'task_job_id' => 22622, 'result_status' => 'evaluated', 'created_at' => '2026-07-25 16:44:02', 'task_file_history_id' => 1, 'task_job_status' => 'completed'],
            ],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame(1119554, $rows[1]['id']);
        self::assertSame('Edited by Remove Subtitles in Other Languages', $rows[1]['fate_label']);
        self::assertSame('Edited', $rows[1]['status_label']);
        self::assertSame('Remove Subtitles in Other Languages', $rows[1]['replaced_by_task']);
        self::assertSame(22622, $rows[1]['replaced_by_job']);
        self::assertIsString($rows[1]['fate_detail']);
        self::assertStringContainsString('job #22622', $rows[1]['fate_detail']);
        // The raw enum never reaches the label. It is Details-only from here on.
        self::assertStringNotContainsString('Processed', (string) $rows[1]['fate_label']);

        // The changing task is visible, not filed under the "Skipped" toggle.
        self::assertFalse($vm['has_no_impact_tasks']);
    }

    public function testSplitTaskNamesATrashedSourceWithoutASingleSuccessor(): void
    {
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path' => '/library/show',
            'media_item_id' => 42,
            'files' => [
                ['id' => 1, 'deleted_at' => '2026-08-01 10:00:00', 'filename' => 'combined.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2026-08-01 09:00:00', 'created_at' => '2026-08-01 09:00:00', 'deleted_reason' => DeleteReason::TRASHED],
            ],
            'task_rows' => [
                ['media_file_id' => 1, 'new_media_file_id' => 0, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'task_job_id' => 92, 'result_status' => 'evaluated', 'created_at' => '2026-08-01 10:00:00', 'task_file_history_id' => 7, 'task_job_status' => 'completed'],
            ],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];
        self::assertSame('Split', $rows[0]['status_label']);
        self::assertSame('Split by Split Multi-Episode Files', $rows[0]['fate_label']);
    }

    /**
     * Only successor-bearing fates take attribution. "Missing" means a scan found
     * the path gone. No task did that, and "Missing by <task>" would be a lie.
     */
    public function testFatesWithoutASuccessorFallBackToTheirOwnExplanation(): void
    {
        $payload = [
            'selected_media_file_id' => 2,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 2, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-08 00:00:00', 'created_at' => '2026-07-08 00:00:00', 'deleted_reason' => null],
                ['id' => 1, 'deleted_at' => '2026-07-07 00:00:00', 'filename' => 'gone.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2026-07-06 00:00:00', 'created_at' => '2026-07-06 00:00:00', 'deleted_reason' => DeleteReason::MISSING],
            ],
            'task_rows'              => [
                ['media_file_id' => 1, 'new_media_file_id' => 2, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'task_job_id' => 7, 'result_status' => 'evaluated', 'created_at' => '2026-07-06 01:00:00', 'task_file_history_id' => 1, 'task_job_status' => 'completed'],
            ],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame('Missing', $rows[1]['fate_label']);
        self::assertSame('', $rows[1]['replaced_by_task']);
        self::assertIsString($rows[1]['fate_detail']);
        self::assertStringContainsString('gone from disk', $rows[1]['fate_detail']);
    }

    /**
     * A version with a fate but no producing task still explains itself in plain
     * words rather than echoing the storage enum.
     */
    #[DataProvider('fateExplanationProvider')]
    public function testEveryFateCarriesAPlainEnglishExplanation(string $reason, string $expectedLabel, string $expectedFragment): void
    {
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => '2026-07-07 00:00:00', 'filename' => 'b.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2026-07-06 00:00:00', 'created_at' => '2026-07-06 00:00:00', 'deleted_reason' => $reason, 'had_trash_copy' => true],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame($expectedLabel, $rows[0]['fate_label']);
        self::assertIsString($rows[0]['fate_detail']);
        self::assertStringContainsString($expectedFragment, $rows[0]['fate_detail']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function fateExplanationProvider(): array
    {
        return [
            'processed'           => [DeleteReason::PROCESSED, 'Replaced', 'rewrote this file'],
            'consumed'            => [DeleteReason::CONSUMED, 'Consumed', 'split into separate files'],
            'upload_replaced'     => [DeleteReason::UPLOAD_REPLACED, 'Replaced', 'An upload replaced'],
            'missing'             => [DeleteReason::MISSING, 'Missing', 'gone from disk'],
            'trashed'             => [DeleteReason::TRASHED, 'Trashed', 'trash folder'],
            'rolled_back'         => [DeleteReason::ROLLED_BACK, 'Rolled back', 'rolled back'],
            'duplicate_live_path' => [DeleteReason::DUPLICATE_LIVE_PATH, 'Deduplicated', 'duplicate'],
            'renamed'             => [DeleteReason::RENAMED, 'Renamed', 'renamed in the same folder'],
            'library_deleted'     => [DeleteReason::LIBRARY_DELETED, 'Library deleted', 'was deleted'],
            'excluded'            => [DeleteReason::EXCLUDED, 'Hidden by an exclusion rule', 'an exclusion rule now covers its path'],
            'unrecorded'          => ['', 'Removed', 'without a recorded reason'],
        ];
    }

    public function testReleaseNameCollapsesDanglingDoubleDashLeftByStrippedTags(): void
    {
        // Bracket groups between two " - " separators leave "001 - - Red Night"
        // after stripping; the clean title must read with a single dash.
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path'             => '/media/Series/ANIME/Show/Season 01/x.mkv',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 1, 'deleted_at' => null, 'filename' => '11eyes (2009) - S01E01 - 001 - [CMv1][HDTV-1080p][10bit][x265][Opus 2.0][JA] - Red Night.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2026-07-08 00:00:00', 'created_at' => '2026-07-08 00:00:00', 'deleted_reason' => null],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame('11eyes (2009) - S01E01 - 001 - Red Night', $rows[0]['clean_title']);
        self::assertStringNotContainsString(' - - ', (string) $rows[0]['clean_title']);
    }

    public function testFileHistoryViewModelParsesReleaseNameAndNumbersVersions(): void
    {
        $payload = [
            'selected_media_file_id' => 799187,
            'scope_path'             => '/media/Series/ANIME/Show (2026)/Season 01/x.mkv',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 799187, 'deleted_at' => null, 'filename' => 'Show - S01E01 - 001 - [CR][WEBDL-1080p][x264][EAC3 2.0][JA] - Real Title -Kitsune.mkv', 'file_extension' => 'mkv', 'file_size' => 1_503_238_553, 'file_mtime' => '2026-07-06 20:07', 'created_at' => '2026-07-06 20:07', 'deleted_reason' => null],
                ['id' => 799185, 'deleted_at' => '2026-07-07 03:07', 'filename' => 'Show - S01E01 - 001 - [CR][WEBDL-1080p] - Real Title -Kitsune.mkv', 'file_extension' => 'mkv', 'file_size' => 1_500_000_000, 'file_mtime' => '2026-07-06 20:04', 'created_at' => '2026-07-06 20:04', 'deleted_reason' => 'moved'],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame('S01E01', $rows[0]['episode_code']);
        self::assertSame('Real Title', $rows[0]['clean_title']);
        $tags = $rows[0]['tags'];
        self::assertIsArray($tags);
        self::assertContains('WEBDL-1080p', $tags);
        self::assertSame('live', $rows[0]['status_key']);
        self::assertTrue($rows[0]['is_newest']);
        // Newest first to the top row is the highest version number.
        self::assertSame(2, $rows[0]['version_number']);

        self::assertSame('moved', $rows[1]['status_key']);
        self::assertSame('Moved', $rows[1]['status_label']);
        self::assertSame(1, $rows[1]['version_number']);
    }

    public function testHistoryDatesAreParsedAsUtcRegardlessOfProcessTimezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        // A timezone ahead of UTC: naive-UTC strings misread in this zone would
        // land in the future relative to time(), which is what previously
        // clamped every "just now" label forever instead of counting up.
        date_default_timezone_set('Asia/Tokyo');
        try {
            $threeHoursAgoUtc = gmdate('Y-m-d H:i:s', time() - 3 * 3600);

            $payload = [
                'selected_media_file_id' => 1,
                'scope_path'             => '/library/show',
                'media_item_id'          => 42,
                'files'                  => [
                    ['id' => 1, 'deleted_at' => $threeHoursAgoUtc, 'filename' => 'b.mp4', 'file_extension' => 'mp4', 'file_size' => 4096, 'file_mtime' => $threeHoursAgoUtc, 'created_at' => $threeHoursAgoUtc, 'deleted_reason' => 'processed'],
                ],
                'task_rows'              => [],
            ];

            $vm = $this->presenter->buildFileHistoryViewModel($payload);
            /** @var list<array<string, mixed>> $rows */
            $rows = $vm['history_rows'];

            $expectedTimestamp = strtotime($threeHoursAgoUtc . ' UTC');
            self::assertIsInt($expectedTimestamp);
            self::assertSame($threeHoursAgoUtc, $rows[0]['deleted_at_raw']);
            self::assertSame(gmdate('Y-m-d H:i:s', $expectedTimestamp), $rows[0]['deleted_at_label']);
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testProcessedDeletedReasonMapsToReplacedStatus(): void
    {
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 2, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2024-01-01 00:00:00', 'created_at' => '2024-01-01 00:00:00', 'deleted_reason' => null],
                ['id' => 1, 'deleted_at' => '2024-02-01 00:00:00', 'filename' => 'b.mp4', 'file_extension' => 'mp4', 'file_size' => 4096, 'file_mtime' => '2024-01-15 00:00:00', 'created_at' => '2024-01-15 00:00:00', 'deleted_reason' => 'processed'],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame('replaced', $rows[1]['status_key']);
        self::assertSame('Replaced', $rows[1]['status_label']);
    }

    /**
     * Typed DeleteReason values that used to collapse into a generic "Removed"
     * now read distinctly (consumed / rolled_back / trashed / duplicate), while
     * still reusing the existing color keys so no CSS changes are required.
     */
    #[DataProvider('typedDeleteReasonProvider')]
    public function testTypedDeleteReasonsMapToDistinctLabels(string $reason, string $expectedKey, string $expectedLabel): void
    {
        $payload = [
            'selected_media_file_id' => 1,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 2, 'deleted_at' => null, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 2048, 'file_mtime' => '2024-01-01 00:00:00', 'created_at' => '2024-01-01 00:00:00', 'deleted_reason' => null],
                ['id' => 1, 'deleted_at' => '2024-02-01 00:00:00', 'filename' => 'b.mp4', 'file_extension' => 'mp4', 'file_size' => 4096, 'file_mtime' => '2024-01-15 00:00:00', 'created_at' => '2024-01-15 00:00:00', 'deleted_reason' => $reason],
            ],
            'task_rows'              => [],
        ];

        $vm = $this->presenter->buildFileHistoryViewModel($payload);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        self::assertSame($expectedKey, $rows[1]['status_key']);
        self::assertSame($expectedLabel, $rows[1]['status_label']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function typedDeleteReasonProvider(): array
    {
        return [
            'consumed'            => [DeleteReason::CONSUMED, 'replaced', 'Consumed'],
            'rolled_back'         => [DeleteReason::ROLLED_BACK, 'removed', 'Rolled back'],
            'trashed'            => [DeleteReason::TRASHED, 'removed', 'Trashed'],
            'folder_trashed'      => [DeleteReason::FOLDER_TRASHED, 'removed', 'Trashed'],
            'duplicate_live_path' => [DeleteReason::DUPLICATE_LIVE_PATH, 'removed', 'Deduplicated'],
            'renamed'             => [DeleteReason::RENAMED, 'moved', 'Renamed'],
            'missing'             => [DeleteReason::MISSING, 'missing', 'Missing'],
            'library_path_deleted' => [DeleteReason::LIBRARY_PATH_DELETED, 'removed', 'Path removed'],
            'legacy_upgrade_freetext' => ['upgraded by conversion', 'replaced', 'Replaced'],
        ];
    }

    private static function noTrackReverts(): TrackPropertyReverter
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return $reverter;
    }

    /** @return array<string, mixed> The row of a version an in-place edit replaced. */
    private function inPlaceEditRow(?TrackPropertyReverter $reverter, bool $hadTrashCopy = false): array
    {
        $vm = $this->presenterWith(FixedWritePolicy::readAndWrite(), $reverter)->buildFileHistoryViewModel([
            'selected_media_file_id' => 2,
            'scope_path'             => '/library/show',
            'media_item_id'          => 42,
            'files'                  => [
                ['id' => 2, 'deleted_at' => '2026-07-07 00:00:00', 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'file_size' => 4096, 'file_mtime' => '2026-07-06 00:00:00', 'created_at' => '2026-07-06 00:00:00', 'deleted_reason' => DeleteReason::PROCESSED, 'file_path' => '/library/show/a.mkv', 'had_trash_copy' => $hadTrashCopy],
            ],
            'task_rows'              => [],
        ]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $vm['history_rows'];

        return $rows[0];
    }

    public function testAnInPlaceEditWithNothingToRestoreHidesRestoreAndSaysNoCopyWasKept(): void
    {
        $row = $this->inPlaceEditRow(null);

        self::assertFalse($row['show_restore']);
        self::assertFalse($row['can_restore']);
        self::assertTrue($row['no_copy_kept']);
        self::assertSame('A task changed this file and kept no copy of this version.', $row['fate_detail']);
    }

    /** The copy existed and expired, which is a different answer from never having one. */
    public function testACopyThatExpiredKeepsItsRestoreControlAndReason(): void
    {
        $row = $this->inPlaceEditRow(null, true);

        self::assertTrue($row['show_restore']);
        self::assertFalse($row['can_restore']);
        self::assertFalse($row['no_copy_kept']);
        self::assertSame('The file for this version no longer exists in the trash folder.', $row['restore_title']);
        self::assertSame('This version goes back to its old path. The version that replaced it, and any other file at that path, move to the trash. Your media managers and media servers are told.', $row['restore_detail']);
    }

    public function testAStoredEditOffersRestoreAndSaysWhatItWrites(): void
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::ready(new TrackPropertyRevert(1, 1, []), MediaFile::fromRow(['id' => 3]), 70));

        $row = $this->inPlaceEditRow($reverter);

        self::assertTrue($row['show_restore']);
        self::assertTrue($row['can_restore']);
        self::assertFalse($row['no_copy_kept']);
        self::assertIsString($row['restore_title']);
        self::assertStringContainsString('track languages, titles, and flags', $row['restore_title']);
        self::assertIsString($row['restore_detail']);
        self::assertStringContainsString('keeps its current name', $row['restore_detail']);
        self::assertIsString($row['fate_detail']);
        self::assertStringContainsString('stored the values it changed', $row['fate_detail']);
    }

    public function testAStoredEditTheFileNoLongerAllowsShowsTheReason(): void
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::refused('The file has changed since this edit, so its track properties cannot be written back.'));

        $row = $this->inPlaceEditRow($reverter);

        self::assertTrue($row['show_restore']);
        self::assertFalse($row['can_restore']);
        self::assertSame('The file has changed since this edit, so its track properties cannot be written back.', $row['restore_title']);
    }
}
