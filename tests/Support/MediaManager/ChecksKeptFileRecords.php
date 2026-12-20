<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Utils\PathNormalizer;
use App\MediaManager\FileRecords\RenamedFilePlace;

/**
 * Checks that a task has what Sonarr, Radarr, or Lidarr records for a file written down before it gives the
 * file another path, and that it leaves the file alone when that cannot be written. The test builds its task
 * with {@see fileRecords()}.
 */
trait ChecksKeptFileRecords
{
    private ?RecordingFileRecords $fileRecords = null;

    private function fileRecords(): RecordingFileRecords
    {
        return $this->fileRecords ?? new RecordingFileRecords();
    }

    /**
     * @param array<string, string> $moves The path each file gets, by the one it has.
     * @param \Closure(): mixed $run Runs the task over the files, each time with a task of its own.
     */
    private function assertRecordsAreKeptBeforeTheRename(array $moves, RenamedFilePlace $place, \Closure $run): void
    {
        $contents = array_map(file_get_contents(...), array_combine(array_keys($moves), array_keys($moves)));
        $refusing = new RecordingFileRecords(fails: true);
        $this->fileRecords = $refusing;
        $run();
        self::assertCount(1, $refusing->kept);
        foreach ($contents as $path => $content) {
            self::assertSame($content, file_get_contents($path), 'a file whose record could not be written down stays');
        }

        $keeping = new RecordingFileRecords(onKeep: static function () use ($contents): void {
            foreach ($contents as $path => $content) {
                self::assertSame($content, file_get_contents($path), 'the record is written down before the file moves');
            }
        });
        $this->fileRecords = $keeping;
        $run();
        foreach ($moves as $old => $new) {
            self::assertSame($contents[$old], file_get_contents($new));
        }
        $plain = /** @param array<array-key, string> $paths */ static function (array $paths): array {
            $named = [];
            foreach ($paths as $old => $new) {
                $named[PathNormalizer::normalize((string) $old)] = PathNormalizer::normalize($new);
            }
            ksort($named);

            return $named;
        };
        self::assertCount(1, $keeping->kept);
        self::assertSame($plain($moves), $plain($keeping->kept[0]['moves']));
        self::assertSame($place, $keeping->kept[0]['place']);
    }
}
