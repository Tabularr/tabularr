<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Core\Utils\RowCast;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\RenameFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\RunsTheBatchEngine;

/**
 * Files that trade names in one run of Rename Files, through the batch engine and over a real library.
 * Each video has its new name with its own subtitle and NFO file beside it, whatever batches the run
 * makes, its library row follows it, and the next library scan finds nothing to change.
 */
final class FilesThatTradeNamesTest extends TestCase
{
    use RunsTheBatchEngine;

    /** @return iterable<string, array{array<string, string>, string}> Each file's new name by its old one, and the batch mode. */
    public static function rings(): iterable
    {
        $of = static fn(int ...$numbers): array => array_combine(
            array_map(static fn(int $number): string => sprintf('Show/Season 01/S01E%02d.mkv', $number), $numbers),
            array_map(static fn(int $number): string => sprintf('Show/Season 01/S01E%02d.mkv', $number), [...array_slice($numbers, 1), $numbers[0]]),
        );
        foreach ([BatchMode::SINGLE, BatchMode::TITLE] as $mode) {
            yield 'two files, ' . $mode => [$of(1, 2), $mode];
            yield 'three files, ' . $mode => [$of(3, 1, 2), $mode];
            yield 'five files, ' . $mode => [$of(1, 4, 2, 5, 3), $mode];
            yield 'two rings in one run, ' . $mode => [$of(1, 2) + $of(3, 4, 5), $mode];
            yield 'two files beside files that follow each other, ' . $mode => [
                $of(1, 2) + ['Show/Season 01/S01E03.mkv' => 'Show/Season 01/S01E04.mkv', 'Show/Season 01/S01E04.mkv' => 'Show/Season 01/S01E06.mkv'],
                $mode,
            ];
        }
        yield 'two files of different kinds' => [['Show/Season 01/S01E01.mkv' => 'Show/Season 01/S01E02.mkv', 'Show/Season 01/S01E02.mp4' => 'Show/Season 01/S01E01.mp4'], BatchMode::SINGLE];
    }

    /** @param array<string, string> $names */
    #[DataProvider('rings')]
    public function testEveryFileHasItsNewNameWithWhatIsBesideIt(array $names, string $mode): void
    {
        $before = $this->libraryOf(array_keys($names));

        $this->rename($names, ['batch_mode' => $mode]);

        self::assertEquals(array_fill_keys(array_keys($names), 'done'), $this->listed());
        $expected = [];
        foreach ($names as $from => $to) {
            $expected[$to] = $before[$from];
        }
        ksort($expected);
        $after = $this->state(array_values($names));
        self::assertSame($expected, $after);
        self::assertSame(count($names), $this->db()->querySingle('SELECT COUNT(*) FROM media_file_events WHERE job_id = ' . self::JOB), 'History lists one rename for each file.');
        self::assertSame(0, $this->db()->querySingle("SELECT COUNT(*) FROM scan_owed_work_items WHERE reason IN ('name-trade', 'sidecar-move')"), 'No trade is left to finish.');
        self::assertSame([], glob($this->shows . '/Show/*/.*.trading-names') ?: []);
        $rows = $this->liveRows();
        $this->scan();
        self::assertSame($rows, $this->liveRows(), 'A library scan changes nothing.');
    }

    /**
     * @param array<string, string> $names
     * @param array<string, mixed> $options
     */
    private function rename(array $names, array $options): void
    {
        $entries = [];
        $plan = ['version' => 1, 'mode' => RenamePlan::MODE_EXPLICIT, 'preserve_subtitle_tags' => false, 'rename_sidecars' => true, 'entries' => []];
        foreach ($names as $from => $to) {
            $plan['entries'][] = ['media_file_id' => $this->idOf($from), 'path' => $this->shows . '/' . $from, 'new_name' => basename($to)];
        }
        $parsed = RenamePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $renamePlan = $parsed->getValue();
        self::assertInstanceOf(RenamePlan::class, $renamePlan);
        foreach ($renamePlan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $this->service(TaskPlanRegistry::class)->initialize($renamePlan, $entries);
        $this->runTask($this->service(RenameFiles::class), $options);
    }

    /**
     * Makes each video with a subtitle and an NFO file beside it, scans them, and gives their state.
     *
     * @param list<string> $videos
     * @return array<string, array<string, string>>
     */
    private function libraryOf(array $videos): array
    {
        $files = [];
        foreach ($videos as $video) {
            $stem = substr($video, 0, -4);
            array_push($files, $video, $stem . '.en.srt', $stem . '.nfo');
        }
        $this->library($files);

        return $this->state($videos);
    }

    /**
     * What is on the disk and in the library under each video's name, by the bytes and not by the name.
     *
     * @param list<string> $videos
     * @return array<string, array<string, string>>
     */
    private function state(array $videos): array
    {
        $state = [];
        sort($videos);
        foreach ($videos as $video) {
            $path = $this->shows . '/' . $video;
            $stem = substr($path, 0, -4);
            $state[$video] = [
                'video'    => (string) hash_file('xxh128', $path),
                'subtitle' => (string) hash_file('xxh128', $stem . '.en.srt'),
                'nfo'      => (string) hash_file('xxh128', $stem . '.nfo'),
                'row'      => RowCast::string($this->db()->querySingle("SELECT edge_hash FROM media_files WHERE deleted_at IS NULL AND file_path = '" . $path . "'")),
            ];
        }

        return $state;
    }

    /** @return list<string> */
    private function liveRows(): array
    {
        $rows = [];
        $read = $this->db()->query('SELECT id, media_item_id, file_path, edge_hash FROM media_files WHERE deleted_at IS NULL ORDER BY id');
        while ($read !== false && is_array($row = $read->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = implode('|', array_map(RowCast::string(...), $row));
        }

        return $rows;
    }
}
