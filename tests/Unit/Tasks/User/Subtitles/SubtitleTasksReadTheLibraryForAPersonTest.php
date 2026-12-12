<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveAssTagsFromSrtFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use App\Tasks\User\Subtitles\UploadSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\RunOptionsFactory;

/**
 * A run that a person starts of one of these subtitle tasks on File List Source Automatic reads
 * its files from the library database rather than walk the disk before it starts, as the other
 * subtitle tasks do, and a run that Bazarr or another trigger starts walks as before. Upload
 * Subtitles installs the files of its plan, so it neither walks nor reads the library. A task of
 * these that names no search mode of its own walks again, and this test fails.
 */
final class SubtitleTasksReadTheLibraryForAPersonTest extends TestCase
{
    /** @return iterable<string, array{class-string<ProcessorInterface>}> */
    public static function tasks(): iterable
    {
        foreach ([
            CleanSubtitleFiles::class,
            ConvertSubtitles::class,
            CoverBurnedInSubtitles::class,
            EmbedSubtitles::class,
            ExtractSubtitles::class,
            FixSubtitleFiles::class,
            RemoveAssTagsFromSrtFiles::class,
            RenameSubtitles::class,
            SyncSubtitleFiles::class,
        ] as $class) {
            yield (new ReflectionClass($class))->getShortName() => [$class];
        }
    }

    /** @param class-string<ProcessorInterface> $class */
    #[DataProvider('tasks')]
    public function testAPersonsRunOnAutomaticReadsTheLibrary(string $class): void
    {
        $mode = (new ReflectionClass($class))->newInstanceWithoutConstructor()->getDefaultSearchMode();
        $person = RunOptionsFactory::with(['directories' => ['/media/Shows'], 'file_source' => 'automatic']);
        $person->setStartedByPersonOrSchedule(true);
        $trigger = RunOptionsFactory::with(['directories' => ['/media/Shows'], 'file_source' => 'automatic']);
        $trigger->setStartedByPersonOrSchedule(false);

        self::assertFalse(SearchMode::walksTargets($person, SearchMode::resolve($person, $mode)), 'A person\'s run walks the disk.');
        self::assertSame(SearchMode::FILESYSTEM, SearchMode::resolve($trigger, $mode), 'A trigger\'s run walks.');
    }

    public function testUploadSubtitlesInstallsTheFilesOfItsPlan(): void
    {
        $interfaces = (new ReflectionClass(UploadSubtitles::class))->getInterfaceNames();

        self::assertContains(ProvidesOwnFilesInterface::class, $interfaces);
    }
}
