<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Library\Files\DeleteReason;
use App\Library\Restore\TrashSourceResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Web/Presenters/ComparableVersions.php
 *
 * The Compare buttons of a file's History, and the rows their dialog reads, for a video, a song, and a
 * subtitle file. A rename or a move leaves a row nothing is kept for, so the version is read from a later
 * row of the same bytes.
 */
final class MediaHistoryCompareTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Each row is its content, why it ended, and the day it ended, or nulls for the live file, under the
     * ids 1, 2, 3. What a replacement or a restore put aside is kept, a subtitle's text in the trash and
     * a video's or song's MediaInfo, unless the content is written in lower case. Each button is the
     * version it starts from, the one it names, the rows both are read from, and its tooltip.
     *
     * @param list<array{string, string|null, int|null}> $rows
     * @param list<array{int, int, class-string}> $tasks Each run's input, its output, and its task, the newest first.
     * @param list<array{int, int, int, int, string}> $buttons
     */
    #[DataProvider('histories')]
    public function testCompareOpensAgainstTheNextVersionThroughARowThatCanBeRead(string $extension, array $rows, array $tasks, array $buttons): void
    {
        $trash = $this->createTemporaryDirectory('history-compare');
        $files = [];
        foreach ($rows as $index => [$content, $reason, $day]) {
            $id = $index + 1;
            $kept = in_array($reason, [DeleteReason::CHANGED, DeleteReason::PROCESSED, DeleteReason::ROLLED_BACK], true) && strtoupper($content) === $content;
            if ($kept && $extension === 'srt') {
                file_put_contents($trash . '/' . $id . '.srt', $content);
            }
            $files[] = [
                'id' => $id, 'deleted_at' => $day === null ? null : '2026-12-0' . $day . ' 10:00:00', 'deleted_reason' => $reason,
                'filename' => 'File ' . $id . '.' . $extension, 'file_extension' => $extension, 'file_size' => 5, 'file_mtime' => '2026-12-0' . (ord(strtoupper($content)) - 64) . ' 09:00:00',
                'created_at' => '2026-12-01 10:00:00', 'file_path' => '/m/File ' . $id . '.' . $extension, 'content' => $content, 'line' => 'own',
                'trashed_path' => $kept && $extension === 'srt' ? $trash . '/' . $id . '.srt' : null, 'has_snapshot' => $kept && $extension !== 'srt',
            ];
        }
        usort($files, static fn(array $a, array $b): int => [$a['deleted_at'] !== null, $b['file_mtime'], $b['id']] <=> [$b['deleted_at'] !== null, $a['file_mtime'], $a['id']]);
        $taskRows = [];
        foreach ($tasks as $index => [$input, $output, $task]) {
            $taskRows[] = ['media_file_id' => $input, 'new_media_file_id' => $output, 'task_key' => TaskKeys::of($task), 'task_job_id' => 90 - $index, 'result_status' => 'success',
                'created_at' => '2026-12-05 10:00:00', 'task_file_history_id' => 90 - $index, 'task_job_status' => 'completed'];
        }

        $view = $this->presenter()->buildFileHistoryViewModel(['selected_media_file_id' => 1, 'scope_path' => '/m', 'media_item_id' => 4, 'files' => $files, 'task_rows' => $taskRows]);

        /** @var list<array<string, mixed>> $shown */
        $shown = $view['history_rows'];
        $from = array_map(Cast::toInt(...), array_column($shown, 'compare_from', 'id'));
        $found = [];
        foreach ($shown as $row) {
            $id = Cast::toInt($row['id']);
            $after = Cast::toInt($row['compare_after']);
            if ($after > 0) {
                $found[] = [$id, $after, $from[$id], $from[$after], Cast::toString($row['compare_title'])];
            }
            foreach (is_array($row['tasks']) ? $row['tasks'] : [] as $task) {
                $before = is_array($task) ? Cast::toInt($task['compare_before'] ?? 0) : 0;
                if ($before > 0) {
                    $found[] = [$before, $id, $from[$before], $from[$id], Cast::toString($task['compare_title'] ?? '')];
                }
            }
        }
        sort($found);
        self::assertSame($buttons, $found);
    }

    /** @return iterable<string, array{string, list<array{string, string|null, int|null}>, list<array{int, int, class-string}>, list<array{int, int, int, int, string}>}> */
    public static function histories(): iterable
    {
        [$changed, $processed, $renamed, $moved, $back] = [DeleteReason::CHANGED, DeleteReason::PROCESSED, DeleteReason::RENAMED, DeleteReason::MOVED, DeleteReason::ROLLED_BACK];
        $cases = [
            'replaced, and nothing after' => [[['A', $changed, 1], ['B', null, null]], [], [[1, 2, 1, 2, 'Compare v1 with v2']]],
            'one rename' => [[['A', $changed, 1], ['B', $renamed, 2], ['B', null, null]], [], [[1, 2, 1, 3, 'Compare v1 with v2']]],
            'two renames in a row' => [[['A', $changed, 1], ['B', $renamed, 2], ['B', $renamed, 3], ['B', null, null]], [], [[1, 2, 1, 4, 'Compare v1 with v2']]],
            'a move to another folder' => [[['A', $changed, 1], ['B', $moved, 2], ['B', null, null]], [], [[1, 2, 1, 3, 'Compare v1 with v2']]],
            'a rename undone' => [[['A', $changed, 1], ['B', null, null], ['B', $renamed, 3]], [], [[1, 3, 1, 2, 'Compare v1 with v2']]],
            'renamed before it was replaced' => [[['A', $renamed, 1], ['A', $changed, 2], ['B', null, null]], [], [[2, 3, 2, 3, 'Compare v1 with v2']]],
            'a rename, then a second replacement' => [[['A', $changed, 1], ['B', $renamed, 2], ['B', $changed, 3], ['C', null, null]], [], [[1, 2, 1, 3, 'Compare v1 with v2'], [3, 4, 3, 4, 'Compare v2 with v3']]],
            'a task, then a rename by a task' => [[['A', $processed, 1], ['B', $renamed, 2], ['B', null, null]], [[2, 3, RenameFiles::class], [1, 2, CleanSubtitleFiles::class]], [[1, 2, 1, 3, 'Compare v1 with v2']]],
            'a task, then a rename by Sonarr, and a replacement' => [[['A', $processed, 1], ['B', $renamed, 2], ['B', $changed, 3], ['C', null, null]], [[1, 2, CleanSubtitleFiles::class]], [[1, 2, 1, 3, 'Compare v1 with v2'], [3, 4, 3, 4, 'Compare v2 with v3']]],
            'the next version cannot be read' => [[['A', $changed, 1], ['b', $renamed, 2], ['b', $changed, 3], ['C', null, null]], [], []],
            'the older version cannot be read' => [[['a', $changed, 1], ['B', $renamed, 2], ['B', null, null]], [], []],
            'two versions of the same bytes' => [[['A', $changed, 1], ['A', $changed, 2], ['B', null, null]], [], [[1, 3, 1, 3, 'Compare v1 with v2'], [2, 3, 2, 3, 'Compare v1 with v2']]],
            'the older version restored as a new row' => [[['A', $changed, 1], ['B', $back, 2], ['A', null, null]], [], [[1, 2, 1, 2, 'Compare v1 with v2']]],
            'the older version back on its row' => [[['A', null, null], ['B', $back, 2]], [], []],
            'a version that came back and was replaced again' => [[['A', $changed, 3], ['B', $back, 2], ['C', null, null]], [], [[1, 3, 1, 3, 'Compare v1 with v3']]],
        ];
        foreach (['mkv' => 'video', 'flac' => 'song', 'srt' => 'subtitle'] as $extension => $kind) {
            foreach ($cases as $name => [$rows, $tasks, $buttons]) {
                yield $kind . ': ' . $name => [$extension, $rows, $tasks, $buttons];
            }
        }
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
