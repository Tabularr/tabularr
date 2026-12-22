<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Subtitles\AddSrtFilesFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\AddSrtTrackFromAssOrVtt;
use App\Tasks\User\Subtitles\AddSrtTrackFromImageBasedSubtitles;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtFiles;
use App\Tasks\User\Subtitles\ConvertImageBasedSubtitlesToSrtTracks;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\EditEmbeddedSubtitles;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\RemoveAssTagsFromEmbeddedSrt;
use App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleTracks;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every task that reads a subtitle track inside a video reaches {@see EmbeddedSubtitleReader} through
 * what it is given, and `SubtitleTrackReadsGoThroughTheReaderRule` keeps any of them from building a
 * read of its own, so each one reads its tracks through the reader.
 */
final class SubtitleTasksReadThroughTheReaderTest extends TestCase
{
    /** How many steps of constructor parameters the search follows from a task. */
    private const int DEPTH = 4;

    /** @return iterable<string, array{class-string}> */
    public static function tasks(): iterable
    {
        foreach ([
            AddSrtFilesFromImageBasedSubtitles::class,
            AddSrtTrackFromAssOrVtt::class,
            AddSrtTrackFromImageBasedSubtitles::class,
            CheckSubtitleLanguages::class,
            CleanEmbeddedSubtitles::class,
            ConvertAssToSrt::class,
            ConvertImageBasedSubtitlesToSrtFiles::class,
            ConvertImageBasedSubtitlesToSrtTracks::class,
            ConvertVttToSrt::class,
            EditEmbeddedSubtitles::class,
            EditSubtitleTracksInStagedFiles::class,
            ExtractSubtitles::class,
            FixEmbeddedSubtitles::class,
            RemoveAssTagsFromEmbeddedSrt::class,
            SetLanguagesOfUndeterminedSubtitleTracks::class,
            SyncEmbeddedSubtitles::class,
            TrimSubtitlesToVideoDuration::class,
        ] as $task) {
            yield substr(strrchr($task, '\\') ?: $task, 1) => [$task];
        }
    }

    /** @param class-string $task */
    #[DataProvider('tasks')]
    public function testTheTaskReadsItsTracksThroughTheReader(string $task): void
    {
        self::assertNotNull(self::pathTo($task), $task . ' reaches no EmbeddedSubtitleReader through what it is given.');
    }

    /**
     * The chain of classes from a task to the reader, null when none is within the depth.
     *
     * @param class-string $from
     * @return list<string>|null
     */
    private static function pathTo(string $from): ?array
    {
        $queue = [[$from]];
        $seen = [$from => true];
        while ($queue !== []) {
            $path = array_shift($queue);
            $class = $path[array_key_last($path)];
            if ($class === EmbeddedSubtitleReader::class) {
                return $path;
            }
            if (count($path) > self::DEPTH || !class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if (str_starts_with($name, 'App\\') && !isset($seen[$name])) {
                    $seen[$name] = true;
                    $queue[] = [...$path, $name];
                }
            }
        }

        return null;
    }
}
