<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\Library\Cleanup\TrashFileMover;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaProcessing\Subtitles\Naming\NameAndLanguagePreview;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleTrackEditPlanner;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RenameSubtitles;
use App\Tasks\User\Subtitles\SyncEmbeddedSubtitles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/**
 * A real {@see SubtitleApplyRouter} over a given inventory, with the real task definitions,
 * the real gates and the real Name and language preview, and the task launch handed to the
 * using test.
 *
 * `$records` holds the stored MediaInfo of each video by id, which Name and language reads to
 * plan an Edit Tracks entry. {@see mkvRecord()} builds one with a video, an audio and the
 * given text tracks.
 */
trait BuildsSubtitleApplyRouter
{
    use \Tests\Support\AssertsResults;

    /**
     * @param (\Closure(array<array-key, mixed>): Result<mixed>)|null $launch
     * @param array<int, MediaInfoRecord> $records
     */
    private function subtitleApplyRouter(SubtitleInventoryService $inventory, ?\Closure $launch = null, array $records = []): SubtitleApplyRouter
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 3));
        [, $cleaner] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));

        $real = new TaskRegistry();
        $definitions = [];
        foreach ([TaskKeys::of(CleanSubtitleFiles::class), TaskKeys::of(FixSubtitleFiles::class), TaskKeys::of(CleanEmbeddedSubtitles::class), TaskKeys::of(FixEmbeddedSubtitles::class), TaskKeys::of(SyncSubtitleFiles::class), TaskKeys::of(SyncEmbeddedSubtitles::class), TaskKeys::of(ConvertSubtitles::class), TaskKeys::of(ConvertAssToSrt::class), TaskKeys::of(ConvertVttToSrt::class), TaskKeys::of(RenameSubtitles::class), TaskKeys::of(EditTracks::class), TaskKeys::of(ExtractSubtitles::class), TaskKeys::of(EmbedSubtitles::class), TaskKeys::of(MoveToTrash::class), TaskKeys::of(\App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles::class), TaskKeys::of(\App\Tasks\User\Subtitles\EditEmbeddedSubtitles::class), TaskKeys::of(\App\Tasks\User\Subtitles\EditSubtitleFiles::class)] as $taskKey) {
            $definitions[$taskKey] = $real->get($taskKey);
        }
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturnCallback(static fn(string $key): ?TaskDefinition => $definitions[$key] ?? null);
        $registry->method('keyFor')->willReturnCallback(
            static fn(string $class): string => isset($definitions[$real->keyFor($class)]) ? $real->keyFor($class) : '',
        );

        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(
            static fn(array $input): Result => $launch === null ? Result::successWithArray(['job_id' => 71, 'status' => 'starting']) : $launch($input),
        );

        $mediaInfo = self::createStub(MediaInfoRepository::class);
        $mediaInfo->method('findRecordByMediaFileId')->willReturnCallback(
            static fn(int $id): Result => isset($records[$id]) ? Result::successWithObject($records[$id]) : Result::success(),
        );

        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $languages = new LanguageUtils();

        return new SubtitleApplyRouter(
            $inventory,
            SubtitleFilePlanAdmissionFactory::reader(),
            new SubtitleApplyGates($cleaner, new SubtitleLanguageFromName($languages, new LanguageMatcher($languages)), new TaskRunFileFactory(), self::createStub(TrashFileMover::class), StyledAssCheckFactory::empty()),
            new NameAndLanguagePreview(new SubtitleFileNamer(new SubtitleNameParser($languages))),
            new SubtitleTrackEditPlanner($mediaInfo, new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())), $languages, $resultHandler),
            $languages,
            $registry,
            $handler,
            $resultHandler,
            $logger,
        );
    }

    /**
     * A stored MediaInfo record of an MKV: a video at stream 0, an audio at stream 1, and
     * one text track per row, each row holding `mediainfo_text_tracks` columns.
     *
     * @param list<array<string, mixed>> $textRows
     */
    private static function mkvRecord(int $mediaFileId, array $textRows): MediaInfoRecord
    {
        return (new MediaInfoRecordBuilder())
            ->setGeneral(self::assertSucceeded(MediaInfoGeneral::fromRow(['media_file_id' => $mediaFileId, 'format' => 'Matroska'])))
            ->setVideoTracks([self::assertSucceeded(MediaInfoVideo::fromRow(['id' => 1, 'media_file_id' => $mediaFileId, 'stream_order' => 0, 'unique_id' => '11', 'format' => 'AVC', 'default' => 1, 'forced' => 0]))])
            ->setAudioTracks([self::assertSucceeded(MediaInfoAudio::fromRow(['media_file_id' => $mediaFileId, 'stream_order' => 1, 'unique_id' => '22', 'format' => 'AAC', 'language' => 'en', 'default' => 1, 'forced' => 0]))])
            ->setTextTracks(array_map(
                static fn(array $row): MediaInfoText => self::assertSucceeded(MediaInfoText::fromRow(['media_file_id' => $mediaFileId, 'default' => 0, 'forced' => 0, ...$row])),
                $textRows,
            ))
            ->build();
    }
}
