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
 * Adds a stereo AAC track made from a video's main audio track, for a TV, a phone, or a browser
 * that cannot play the main track's format or its channels, as {@see AbstractAddAudioTrackTask}
 * describes. A main track that is already AAC with 2 channels or fewer plays everywhere, so such
 * a file keeps its tracks.
 */
#[Task(
    key          : 'ee4009d0',
    label        : 'Add Stereo AAC Track',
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
    description  : 'A stereo AAC track made from the main audio track is added beside it, for TVs, phones, and browsers that cannot play the main track\'s format or channels. MKV, MP4, M4V, and MOV files keep their container.',
    icon         : 'fa-headphones',
    category     : 'audio',
    changeVerb   : 'edited',
    defaults     : [
        'include_extensions' => VideoContainers::REWRITE_TRACKS,
        'bitrate_kbps'       => self::DEFAULT_BITRATE_KBPS,
        'downmix'            => self::DEFAULT_DOWNMIX,
        'track_title'        => self::DEFAULT_TRACK_TITLE,
        'every_language'     => self::DEFAULT_EVERY_LANGUAGE,
        'make_default'       => self::DEFAULT_MAKE_DEFAULT,
    ],
    optionsSchema: [
        [
            'key'         => 'bitrate_kbps',
            'type'        => 'number',
            'label'       => 'Bitrate',
            'description' => 'The new track is encoded at this bitrate.',
            'min'         => 64,
            'max'         => 320,
            'unit'        => 'kbps',
        ],
        [
            'key'         => 'downmix',
            'type'        => 'select',
            'label'       => 'Downmix',
            'description' => 'How a track with more than 2 channels is mixed into 2. Standard mixes every channel in as FFmpeg does, and ' . NameMark::OPEN . 'Louder Dialogue' . NameMark::CLOSE . ' lifts the voices above the music and the effects.',
            'options'     => [
                ['value' => self::DOWNMIX_STANDARD, 'label' => 'Standard'],
                ['value' => self::DOWNMIX_DIALOGUE, 'label' => 'Louder Dialogue'],
            ],
        ],
        [
            'key'         => 'track_title',
            'type'        => 'text',
            'label'       => 'Track Title',
            'description' => 'The title of the new track, such as Stereo. Leave it blank for no title, and a player then names the track by its language and format.',
        ],
        [
            'key'         => 'every_language',
            'type'        => 'checkbox',
            'label'       => 'Add for Every Language',
            'description' => 'The main track of each language gets a stereo AAC track of its own, rather than the file\'s main track alone.',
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
    searchTerms: ['downmix', '2.0', 'transcode'],
)]
class AddStereoAacTrack extends AbstractAddAudioTrackTask
{
    /** A stereo AAC track at 192 kbps sounds as its source does on a TV, a phone, or in a browser. */
    public const int DEFAULT_BITRATE_KBPS = 192;

    public const string DOWNMIX_STANDARD = 'standard';

    public const string DOWNMIX_DIALOGUE = 'dialogue';

    public const string DEFAULT_DOWNMIX = self::DOWNMIX_STANDARD;

    /**
     * The filter Louder Dialogue mixes through: FFmpeg mixes the channels into 2, and its dialogue
     * filter then lifts what the two channels share, which is where a mix puts the voices.
     */
    public const string DIALOGUE_FILTER = 'aformat=channel_layouts=stereo,dialoguenhance';

    #[\Override]
    protected function isSource(TrackSnapshot $track): bool
    {
        return !$this->isAdded($track);
    }

    #[\Override]
    protected function isAdded(TrackSnapshot $track): bool
    {
        return self::familyOf($track) === 'aac' && $track->channels !== null && $track->channels <= 2;
    }

    #[\Override]
    protected function addedFrom(TrackSnapshot $source, int $audioIndex): AddedAudioTrack
    {
        return new AddedAudioTrack(
            sourceAudioIndex: $audioIndex,
            encoder: 'aac',
            channels: 2,
            bitrateKbps: $this->bitrate(),
            language: $this->languageFor($source),
            title: $this->trackTitle(),
            filter: $this->downmix() === self::DOWNMIX_DIALOGUE ? self::DIALOGUE_FILTER : '',
            sampleRate: self::sampleRateFor($source),
            isDefault: $this->makesDefault(),
        );
    }

    #[\Override]
    protected function addedFormat(): string
    {
        return 'AAC';
    }

    #[\Override]
    protected function addedWithArticle(): string
    {
        return 'a stereo AAC track';
    }

    #[\Override]
    protected function addedNoun(): string
    {
        return 'stereo AAC track';
    }

    #[\Override]
    protected function addedNouns(): string
    {
        return 'stereo AAC tracks';
    }

    private function bitrate(): int
    {
        return min(320, max(64, Cast::toInt($this->taskRunOptions->get('bitrate_kbps', self::DEFAULT_BITRATE_KBPS), self::DEFAULT_BITRATE_KBPS)));
    }

    private function downmix(): string
    {
        return Cast::toString($this->taskRunOptions->get('downmix', self::DEFAULT_DOWNMIX), self::DEFAULT_DOWNMIX);
    }
}
