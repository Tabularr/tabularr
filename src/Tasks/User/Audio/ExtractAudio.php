<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Extraction\AbstractTrackExtractionTask;
use App\Tasks\TrackSelection\TrackTaskOption;

/** Extracts selected audio tracks to individual Matroska audio files without changing the video. */
#[Task(
    key: '180b9ff0',
    label: 'Extract Audio',
    writesFiles: true,
    schedulable: Schedulable::RepeatsEveryRun,
    triggerable : Triggerable::Yes,
    description: 'Audio tracks are extracted from video files to separate files.',
    icon: 'fa-file-audio',
    category: 'audio',
    changeVerb: 'extracted',
    mutatesFiles: false,
    offersUndo: false,
    hiddenSharedOptions: ['update_version_tag'],
    toolsFor: [
        'A file it extracts tracks from' => [ExternalTool::MkvMerge],
    ],
    defaults: [
        ...TrackTaskOption::DEFAULTS,
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'skip_processed' => false,
        'destination_folder' => self::DEFAULT_DESTINATION_FOLDER,
        'hidden_files' => self::DEFAULT_HIDDEN_FILES,
        'languages' => self::DEFAULT_LANGUAGES,
        'audio_codecs' => self::DEFAULT_AUDIO_CODECS,
        'commentary_tracks' => self::DEFAULT_COMMENTARY_TRACKS,
        'overwrite_existing' => self::DEFAULT_OVERWRITE_EXISTING,
    ],
    optionsSchema: [
        self::DESTINATION_FIELD,
        ['key' => 'hidden_files', 'type' => 'checkbox', 'label' => 'Hide Output Files', 'description' => 'Audio filenames begin with a dot.', 'warning' => self::HIDDEN_OUTPUT_WARNING],
        ['key' => 'languages', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioLanguage, 'heading' => 'Tracks', 'label' => 'Track Languages to Extract', 'description' => 'Only tracks in these languages are extracted, English by default. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own. Clear the field to extract every language.',
            'earlier_defaults' => [['version' => 4, 'value' => [], 'saved' => TaskOptionHistory::KEEP]]],
        ['key' => 'audio_codecs', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioCodec, 'heading' => 'Tracks', 'label' => 'Audio Codecs to Extract', 'description' => 'Only tracks in these codecs are extracted. Leave blank to extract all codecs.'],
        ['key' => 'commentary_tracks', 'type' => 'checkbox', 'heading' => 'Tracks', 'label' => 'Extract Commentary Tracks', 'description' => 'Commentary and descriptive audio tracks are extracted too.'],
        ...TrackTaskOption::FIELDS,
        self::OVERWRITE_FIELD,
    ],
    searchTerms: ['demux'],
)]
class ExtractAudio extends AbstractTrackExtractionTask implements UsesDetailedMediaInfoInterface
{
    /**
     * English, so a run extracts one language rather than every audio track a video holds. A
     * person who clears the field gets every language, and a saved set of options from before the
     * change that left the field out keeps every language, as its earlier default says.
     *
     * @var list<string>
     */
    public const array DEFAULT_LANGUAGES = ['en', 'enm'];

    /**
     * The codec of a track and its role, such as commentary, which a fast read can leave unknown,
     * as for a DTS-HD Master Audio track it stores as DTS or an AC-3 track whose service kind it
     * did not read. The run names them while it leaves tracks out by them, which Extract
     * Commentary Tracks does while it is off, so a fast-read file waits rather than gives the
     * wrong tracks.
     */
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        $fields = [];
        if ($this->taskOptions->getList('audio_codecs', self::DEFAULT_AUDIO_CODECS) !== []) {
            $fields[] = DetailedMediaInfoField::AudioFormat;
        }
        $rule = TrackTaskOption::rule($this->taskOptions);
        if (!Cast::toBool($this->taskOptions->get('commentary_tracks', self::DEFAULT_COMMENTARY_TRACKS))
            || $rule->requiredRoles !== [] || $rule->excludedRoles !== []) {
            $fields[] = DetailedMediaInfoField::AudioServiceKind;
        }

        return $fields === [] ? DetailedMediaInfoNeed::none() : DetailedMediaInfoNeed::ofEveryTrack(...$fields);
    }

    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it picks the tracks to extract by their codec or their role, such as commentary, because a fast read can get those wrong.");
    }
}
