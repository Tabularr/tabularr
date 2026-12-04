<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Core\Process\ExternalTool;
use App\Core\ValueCatalog;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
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
        ['key' => 'languages', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioLanguage, 'heading' => 'Tracks', 'label' => 'Track Languages to Extract', 'description' => 'Only tracks in these languages are extracted. Leave blank to extract all languages.'],
        ['key' => 'audio_codecs', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioCodec, 'heading' => 'Tracks', 'label' => 'Audio Codecs to Extract', 'description' => 'Only tracks in these codecs are extracted. Leave blank to extract all codecs.'],
        ['key' => 'commentary_tracks', 'type' => 'checkbox', 'heading' => 'Tracks', 'label' => 'Extract Commentary Tracks', 'description' => 'Commentary and descriptive audio tracks are extracted too.'],
        ...TrackTaskOption::FIELDS,
        self::OVERWRITE_FIELD,
    ],
)]
class ExtractAudio extends AbstractTrackExtractionTask {}
