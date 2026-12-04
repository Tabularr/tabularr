<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\EpisodeRename\SeriesRenameStop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Support\EpisodeRenameDatabaseTest;

/**
 * Made-up series with every awkward shape at once, each planned and then renamed on disk by a slow,
 * simple hand that refuses a name that is taken, so the plan is held against what the disk says.
 */
#[CoversClass(EpisodeRenamePlanner::class)]
#[UsesClass(EpisodeRenameFile::class)]
#[UsesClass(SeriesRenamePlan::class)]
#[UsesClass(SeriesRenameStop::class)]
final class EpisodeRenamePlannerPropertyTest extends EpisodeRenameDatabaseTest
{
    private const int SERIES = 250;

    public function testEveryPlannedRenameFindsItsNameFreeAndNoTwoEpisodesEndAtOneNumber(): void
    {
        mt_srand(20261129);
        for ($round = 0; $round < self::SERIES; $round++) {
            $this->reset();
            $files = $this->madeUpSeries();
            $inPart = mt_rand(0, 1) === 1;
            $before = $this->onDisk();

            $planned = $this->planner()->plan(1, 'series', mt_rand(0, 1) === 1, $inPart);
            self::assertTrue($planned->isSuccess(), $planned->getMessage());
            $plan = $planned->getValue();
            $what = 'round ' . $round . ': ' . json_encode(['files' => $files, 'order' => $this->order, 'in part' => $inPart]);

            if ($plan->stop !== null) {
                self::assertSame([], $plan->moves, $what);
                continue;
            }
            foreach ($plan->moves as $path) {
                $file = $plan->file($path);
                self::assertNotNull($file, $what);
                self::assertFileExists($path, $what);
                self::assertFileDoesNotExist($file->newPath, 'A name was taken at its turn, ' . $what);
                if (!is_dir(dirname($file->newPath))) {
                    mkdir(dirname($file->newPath), 0o775, true);
                }
                rename($path, $file->newPath);
            }
            $after = $this->onDisk();
            $contentsBefore = array_values($before);
            $contentsAfter = array_values($after);
            sort($contentsBefore);
            sort($contentsAfter);
            self::assertSame($contentsBefore, $contentsAfter, 'A file was lost, ' . $what);

            // Every file's episodes by the place its name has now. Two files at one place have to hold the same episodes.
            $holders = [];
            foreach ($plan->files as $path => $file) {
                foreach ($file->placesAfter() as $place) {
                    $holders[$place][$file->holds()] = true;
                }
            }
            foreach ($holders as $place => $held) {
                self::assertCount(1, $held, 'Two episodes ended at ' . $place . ', ' . $what);
            }
        }
    }

    private function reset(): void
    {
        foreach (['metadataprovider_entry_matches', 'media_entry_items', 'media_files', 'media_entries', 'media_items', 'media_volumes'] as $table) {
            $this->exec('DELETE FROM ' . $table);
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->show, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }
        $this->order = [];
    }

    /**
     * A series of up to three seasons whose names hold a title or none, with files of two episodes,
     * second versions, files without a match, and an order that shuffles, shifts, folds seasons into
     * one, leaves episodes out, or lists one twice.
     *
     * @return list<string>
     */
    private function madeUpSeries(): array
    {
        $titled = mt_rand(0, 2) > 0;
        $names = [];
        $ids = [];
        foreach (range(1, mt_rand(1, 3)) as $season) {
            $number = 1;
            $last = mt_rand(1, 6);
            while ($number <= $last) {
                $pair = mt_rand(0, 7) === 0;
                $numbers = $pair ? [$number, $number + 1] : [$number];
                $own = array_map(static fn(int $one): string => mt_rand(0, 11) === 0 ? '' : "e{$season}x{$one}", $numbers);
                $block = sprintf('S%02dE%02d', $season, $number) . ($pair ? sprintf('-E%02d', $number + 1) : '');
                $folder = mt_rand(0, 5) === 0 ? '' : sprintf('Season %02d/', $season);
                $name = $folder . 'Show ' . $block . ($titled ? ' T' . $season . $number : '') . '.mkv';
                $this->episode($name, $season, $numbers, $own);
                $names[] = $name;
                if (mt_rand(0, 9) === 0) {
                    $version = $folder . 'Show ' . $block . ($titled ? ' T' . $season . $number : '') . ' 4K.mkv';
                    $this->episode($version, $season, $numbers, $own);
                    $names[] = $version;
                }
                array_push($ids, ...array_filter($own));
                $number += count($numbers);
            }
        }
        $ids = array_values(array_unique($ids));
        $shape = mt_rand(0, 4);
        if ($shape === 0) {
            shuffle($ids);
        }
        $seasons = $shape === 1 ? 1 : mt_rand(1, 3);
        $shift = $shape === 2 ? mt_rand(1, 3) : 0;
        $at = array_fill(1, $seasons, $shift);
        foreach ($ids as $id) {
            if (mt_rand(0, 14) === 0) {
                continue;
            }
            $season = mt_rand(1, $seasons);
            if ($shape >= 3) {
                $season = min($seasons, (int) substr($id, 1, 1));
            }
            $this->order[] = [$season, ++$at[$season], $id];
            if (mt_rand(0, 19) === 0) {
                $this->order[] = [$season, ++$at[$season], $id];
            }
        }
        if ($this->order === []) {
            $this->order[] = [1, 1, 'nobody'];
        }

        return $names;
    }
}
