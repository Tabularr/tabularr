<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\NameMark;
use App\Library\Files\DeleteReason;
use App\Library\Restore\TrashSourceResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The History dialog of a file lists its own versions first and numbers only those, then the other
 * files of each episode, film, or extra it holds under a heading of their own, because an episode is
 * one identity however many files hold it and another file of it is not a version of this one.
 */
final class MediaHistoryIdentitySectionsTest extends TestCase
{
    public function testOwnVersionsComeFirstAndTheOtherFilesOfEachEpisodeFollowUnnumbered(): void
    {
        $view = $this->presenter()->buildFileHistoryViewModel(self::payload());

        self::assertSame(2, $view['file_count']);
        self::assertSame(2, $view['other_file_count']);
        /** @var list<array{key: string, heading: string, note: string, rows: list<array<string, mixed>>}> $sections */
        $sections = $view['history_sections'];
        self::assertSame(
            [['own', '', '', [30, 20]], ['entry:7', 'Other Files of Episode S01E02', '', [31]], ['entry:8', 'Other Files of Episode S01E03', 'An earlier version of this file was on this episode.', [12]]],
            array_map(static fn(array $s): array => [$s['key'], $s['heading'], $s['note'], array_column($s['rows'], 'id')], $sections),
        );
        self::assertSame([2, 1], array_column($sections[0]['rows'], 'version_number'));
        self::assertSame([0], array_column($sections[1]['rows'], 'version_number'));
    }

    public function testACompareStaysWithinOneLineOfVersions(): void
    {
        /** @var list<array<string, mixed>> $historyRows */
        $historyRows = $this->presenter()->buildFileHistoryViewModel(self::payload())['history_rows'];
        $rows = array_column($historyRows, null, 'id');

        self::assertSame(30, $rows[20]['compare_after']);
        self::assertSame('Compare v1 with v2', $rows[20]['compare_title']);
        self::assertSame(0, $rows[12]['compare_after'], 'the file of another line is not compared with the file listed above it');
    }

    /**
     * A file that was renamed and changed, and then put back, has four rows and two versions: the
     * rename kept the bytes, and the restore brought the first version back under its own number.
     */
    public function testRowsOfTheSameBytesShareAVersionNumberAndAreNotComparedWithEachOther(): void
    {
        $payload = self::payload();
        $row = static fn(int $id, ?string $deletedAt, ?string $reason, string $content): array => [
            ...$payload['files'][0], 'id' => $id, 'deleted_at' => $deletedAt, 'deleted_reason' => $reason, 'content' => $content,
        ];
        $payload['files'] = [
            $row(30, null, null, 'a'),
            $row(20, '2026-12-03 10:00:00', DeleteReason::PROCESSED, 'b'),
            $row(19, '2026-12-02 10:00:00', DeleteReason::PROCESSED, 'a'),
            $row(18, '2026-12-01 10:00:00', DeleteReason::PROCESSED, 'a'),
        ];
        $payload['identities'] = [];
        $view = $this->presenter()->buildFileHistoryViewModel($payload);

        self::assertSame(2, $view['file_count']);
        /** @var list<array<string, mixed>> $historyRows */
        $historyRows = $view['history_rows'];
        $rows = array_column($historyRows, null, 'id');
        self::assertSame([30 => 1, 20 => 2, 19 => 1, 18 => 1], array_column($rows, 'version_number', 'id'));
        // Both rows of version 1 open against version 2, and neither against the other.
        self::assertSame([30 => 0, 20 => 30, 19 => 20, 18 => 20], array_column($rows, 'compare_after', 'id'));
    }

    public function testTheDialogDrawsAHeadingOverEachOtherFileAndNoVersionBadgeOnIt(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/history-file-table.php', $this->presenter()->buildFileHistoryViewModel(self::payload()));

        self::assertStringContainsString('<h3 class="history-identity-head">Other Files of Episode S01E02</h3>', $html);
        self::assertStringContainsString('<p class="history-identity-note">An earlier version of this file was on this episode.</p>', $html);
        self::assertStringContainsString('2 versions', $html);
        self::assertStringContainsString('2 other files', $html);
        self::assertSame(2, substr_count($html, '>v2<') + substr_count($html, '>v1<'));
        self::assertSame(3, substr_count($html, '<ol class="history-timeline">'));
    }

    /**
     * A task's description and a run's summary name a control in its mark, and the timeline draws
     * the name as a name and no mark as a character.
     */
    public function testATaskRowDrawsTheNamesItsDescriptionAndItsSummaryMark(): void
    {
        $payload = self::payload();
        $payload['task_rows'] = [[
            'media_file_id' => 30, 'task_key' => '007417ad', 'task_job_id' => 9, 'result_status' => 'success',
            'created_at' => '2026-12-03 10:00:00', 'task_file_history_id' => 1, 'task_job_status' => 'completed',
            'report_summary' => NameMark::fromStars('Output is waiting in *Staged Files*'),
        ]];
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('partials/history-file-table.php', $this->presenter()->buildFileHistoryViewModel($payload));

        self::assertStringContainsString('chosen in <span class="option-name">Edit Subtitles</span>.', $html);
        self::assertStringContainsString('Output is waiting in <span class="option-name">Staged Files</span>', $html);
        self::assertStringNotContainsString(NameMark::OPEN, $html);
    }

    /**
     * @return array{files: list<array{id: int, deleted_at: string|null, deleted_reason: string|null, filename: string, file_extension: string, file_size: int, file_mtime: string, created_at: string, file_path: string, line: string, has_snapshot: bool}>, identities: list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>, task_rows: array{}, selected_media_file_id: int, scope_path: string, media_item_id: int}
     */
    private static function payload(): array
    {
        $file = static fn(int $id, ?string $deletedAt, string $line, string $name): array => [
            'id' => $id, 'deleted_at' => $deletedAt, 'deleted_reason' => $deletedAt === null ? null : DeleteReason::PROCESSED,
            'filename' => $name, 'file_extension' => 'mkv', 'file_size' => 100, 'file_mtime' => '2026-12-01 10:00:00',
            'created_at' => '2026-12-01 10:00:00', 'file_path' => '/tv/Show/' . $name, 'line' => $line, 'has_snapshot' => true,
        ];

        return [
            'selected_media_file_id' => 30, 'scope_path' => '/tv/Show/Show - S01E02.mkv', 'media_item_id' => 4,
            'files' => [
                $file(30, null, 'own', 'Show - S01E02.mkv'),
                $file(31, null, 'entry:7', 'Show - S01E02 - Copy.mkv'),
                $file(20, '2026-12-02 10:00:00', 'own', 'Show - S01E03.mkv'),
                $file(12, '2026-11-02 10:00:00', 'entry:8', 'Show - S01E03 - Old.mkv'),
            ],
            'identities' => [
                ['key' => 'entry:7', 'kind' => 'episode', 'volume' => 1, 'number' => 2, 'held_before' => false, 'file_ids' => [31]],
                ['key' => 'entry:8', 'kind' => 'episode', 'volume' => 1, 'number' => 3, 'held_before' => true, 'file_ids' => [12]],
            ],
            'task_rows' => [],
        ];
    }

    private function presenter(): MediaHistoryPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : \App\Config\SettingsRegistry::defaultFor($key),
        );

        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            new ByteFormatter(),
            new TaskRegistry(),
            new DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings()),
            new TrashSourceResolver(self::createStub(LoggerInterface::class), \Tests\Support\TrashLocationsFactory::forConfig($config)),
            FixedWritePolicy::readAndWrite(),
            $reverter,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }
}
