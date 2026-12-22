<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\AddedAudioTrack;
use App\Tasks\AudioTracks\AbstractAddAudioTrackTask;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * Adds an AC3 track made from a video's main audio track when that track is DTS or TrueHD, which
 * many TVs and soundbars cannot pass to the speakers, as {@see AbstractAddAudioTrackTask}
 * describes. AC3 holds 6 channels at most, so a 7.1 track is mixed into 5.1. A file whose main
 * track is in another format plays as it is, so it keeps its tracks.
 */
#[Task(
    key          : 'a0c5135a',
    label        : 'Add AC3 Track from DTS or TrueHD',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    lossy        : true,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::ChooseItems, [
        'label' => 'Choose New Tracks', 'item' => 'new track', 'items' => 'new tracks', 'orders' => false,
        'kept' => 'Added when you apply', 'left' => 'Left out when you apply',
    ]),
    planClass    : ChosenItemsPlan::class,
    outputIsProcessed: true,
    description  : 'An AC3 track made from the main DTS or TrueHD track is added beside it, because many TVs and soundbars cannot pass DTS or TrueHD to the speakers. MKV, MP4, M4V, and MOV files keep their container.',
    icon         : 'fa-volume-low',
    category     : 'audio',
    changeVerb   : 'edited',
    defaults     : [
        'include_extensions' => VideoContainers::REWRITE_TRACKS,
        'bitrate_kbps'       => self::DEFAULT_BITRATE_KBPS,
        'track_title'        => self::DEFAULT_TRACK_TITLE,
        'every_language'     => self::DEFAULT_EVERY_LANGUAGE,
        'make_default'       => self::DEFAULT_MAKE_DEFAULT,
    ],
    optionsSchema: [
        [
            'key'         => 'bitrate_kbps',
            'type'        => 'number',
            'label'       => 'Bitrate',
            'description' => 'The new track is encoded at this bitrate. 640 kbps is the most AC3 holds.',
            'min'         => 192,
            'max'         => 640,
            'unit'        => 'kbps',
        ],
        [
            'key'         => 'track_title',
            'type'        => 'text',
            'label'       => 'Track Title',
            'description' => 'The title of the new track, such as AC3 5.1. Leave it blank for no title, and a player then names the track by its language and format.',
        ],
        [
            'key'         => 'every_language',
            'type'        => 'checkbox',
            'label'       => 'Add for Every Language',
            'description' => 'The main track of each language gets an AC3 track of its own when it is DTS or TrueHD, rather than the file\'s main track alone.',
            'folded'      => true,
        ],
        [
            'key'         => 'make_default',
            'type'        => 'checkbox',
            'label'       => 'Use as Default Track',
            'description' => 'The new track becomes the file\'s ' . NameMark::OPEN . 'Default' . NameMark::CLOSE . ' audio track, so a player that picks the ' . NameMark::OPEN . 'Default' . NameMark::CLOSE . ' track plays it.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    notice: [
        'message' => 'The new track is encoded from the main track, and the main track and every other track are kept as they are.',
        'type' => 'info',
    ],
    toolsFor: [
        'Every file it adds a track to' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    searchTerms: ['Dolby Digital', 'passthrough', 'transcode'],
)]
class AddAc3TrackFromDtsOrTrueHd extends AbstractAddAudioTrackTask
{
    /** 640 kbps is the most AC3 holds, which a Blu-ray's own AC3 track uses for 5.1. */
    public const int DEFAULT_BITRATE_KBPS = 640;

    /** The most channels an AC3 track holds, 5.1. */
    private const int MAX_CHANNELS = 6;

    #[\Override]
    protected function isSource(TrackSnapshot $track): bool
    {
        return in_array(self::familyOf($track), ['dca', 'truehd'], true);
    }

    #[\Override]
    protected function isAdded(TrackSnapshot $track): bool
    {
        return self::familyOf($track) === 'ac3';
    }

    #[\Override]
    protected function addedFrom(TrackSnapshot $source, int $audioIndex): AddedAudioTrack
    {
        return new AddedAudioTrack(
            sourceAudioIndex: $audioIndex,
            encoder: 'ac3',
            channels: min(self::MAX_CHANNELS, max(1, $source->channels ?? self::MAX_CHANNELS)),
            bitrateKbps: $this->bitrate(),
            language: $this->languageFor($source),
            title: $this->trackTitle(),
            sampleRate: self::sampleRateFor($source),
            isDefault: $this->makesDefault(),
        );
    }

    #[\Override]
    protected function addedFormat(): string
    {
        return 'AC-3';
    }

    #[\Override]
    protected function addedWithArticle(): string
    {
        return 'an AC3 track';
    }

    #[\Override]
    protected function addedNoun(): string
    {
        return 'AC3 track';
    }

    #[\Override]
    protected function addedNouns(): string
    {
        return 'AC3 tracks';
    }

    private function bitrate(): int
    {
        return min(640, max(192, Cast::toInt($this->taskRunOptions->get('bitrate_kbps', self::DEFAULT_BITRATE_KBPS), self::DEFAULT_BITRATE_KBPS)));
    }
}
