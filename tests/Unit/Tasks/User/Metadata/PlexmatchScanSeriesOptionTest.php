<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Core\Utils\Cast;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Metadata\AbstractPlexmatchTask;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use PHPUnit\Framework\TestCase;

/**
 * The option of both .plexmatch tasks says what it does: it asks Plex for a library scan of each
 * series folder, which applies a file that was written, changed, or emptied, for a series Plex
 * holds and for one it does not hold yet (Plex 1.43.6.11212, 2026-12-17), and it asks for no
 * metadata refresh, so neither its name nor a text about it speaks of a refresh.
 */
final class PlexmatchScanSeriesOptionTest extends TestCase
{
    public function testWritePlexmatchFilesNamesTheScanOfEachSeriesFolder(): void
    {
        $field = self::field(WritePlexmatchFiles::class);

        self::assertSame('Scan Series in Plex', $field['label'] ?? null);
        self::assertSame('Plex scans each series folder after its file is written, which puts the episodes at the numbers the file gives. When this is off, Plex reads the file at its next scan.', $field['description'] ?? null);
    }

    public function testRemovePlexmatchFilesNamesTheScanOfEachSeriesFolder(): void
    {
        $field = self::field(RemovePlexmatchFiles::class);

        self::assertSame('Scan Series in Plex', $field['label'] ?? null);
        self::assertSame('Plex scans each series folder after its file is emptied, and the file is then deleted. When this is off, the emptied file stays in the folder until a later run has Plex scan the series.', $field['description'] ?? null);
    }

    /** The row of a series whose emptied file waits names the run that deletes it by what that run asks Plex for. */
    public function testAnEmptiedFileWaitsForARunThatHasPlexScanTheSeries(): void
    {
        $reasons = (new \ReflectionClass(AbstractPlexmatchTask::class))->getReflectionConstant('WAITS_FOR_A_REFRESH');
        self::assertNotFalse($reasons);
        self::assertSame('Its .plexmatch is empty and waits for a run that has Plex scan the series', $reasons->getValue());
        $when = $reasons->getAttributes(SkipReason::class)[0]->getArguments()['when'] ?? '';
        self::assertSame('An earlier run emptied the file, and only a run with *Scan Series in Plex* on sees Plex read it and then deletes it. Plex keeps what a file deleted before that said.', $when);
        self::assertSame('waits_for_a_refresh', PlexmatchRefusal::WaitsForARefresh->value, 'The stored value stays, so older rows read the same.');
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function field(string $class): array
    {
        $task = (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
        foreach ($task->optionsSchema as $field) {
            $field = Cast::toStringKeyedArray($field);
            if (($field['key'] ?? null) === AbstractPlexmatchTask::OPTION_REFRESH) {
                return $field;
            }
        }
        self::fail($task->label . ' declares no ' . AbstractPlexmatchTask::OPTION_REFRESH . ' field.');
    }
}
