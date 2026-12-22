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
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackRemoval\AbstractTrackRemovalTask;
use App\Tasks\TrackRemoval\AudioTrackRemovalOptions;
use App\Tasks\TrackRemoval\AudioTrackRemovalSelector;
use App\Tasks\TrackRemoval\RemovalOptionList;
use App\Tasks\TrackRemoval\TrackRemovalSelection;
use App\Tasks\TrackSelection\TrackTaskOption;

/** Removes configured audio tracks while preserving at least one audio track. */
#[Task(
    key: '57ce6efd',
    label: 'Remove Audio Tracks',
    writesFiles: true,
    schedulable: Schedulable::Yes,
    triggerable : Triggerable::Yes,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::ChooseItems, [
        'label' => 'Keep Tracks', 'item' => 'track', 'items' => 'tracks', 'orders' => false,
        'kept' => 'Kept when you apply', 'left' => 'Removed when you apply',
    ]),
    planClass: ChosenItemsPlan::class,
    mutatesFiles: true,
    leavesDiscTreesWhole: true,
    changeVerb: 'edited',
    category: 'audio',
    icon: 'fa-volume-xmark',
    description: 'Audio tracks are removed from MKV, MP4, M4V, and MOV files by language, codec, channels, and role. Each file keeps its container.',
    notice: ['message' => 'A file is skipped when these options would remove every audio track.', 'type' => 'info'],
    requiresOneOf: ['languages_to_keep', 'languages_to_remove', 'codecs_to_keep', 'codecs_to_remove', 'min_channels', 'max_channels', 'remove_commentary', 'remove_audio_description', 'remove_untagged', TrackTaskOption::POSITIONS],
    defaults: [
        'include_extensions' => ['@video'],
        'languages_to_keep' => self::DEFAULT_LANGUAGES_TO_KEEP,
        'languages_to_remove' => self::DEFAULT_LANGUAGES_TO_REMOVE,
        'codecs_to_keep' => self::DEFAULT_CODECS_TO_KEEP,
        'codecs_to_remove' => self::DEFAULT_CODECS_TO_REMOVE,
        'min_channels' => self::DEFAULT_MIN_CHANNELS,
        'max_channels' => self::DEFAULT_MAX_CHANNELS,
        'remove_commentary' => self::DEFAULT_REMOVE_COMMENTARY,
        'remove_audio_description' => self::DEFAULT_REMOVE_AUDIO_DESCRIPTION,
        'remove_untagged' => self::DEFAULT_REMOVE_UNTAGGED,
        ...TrackTaskOption::POSITION_DEFAULTS,
    ],
    optionsSchema: [
        ['key' => 'languages_to_keep', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioLanguage, 'heading' => 'Languages', 'label' => 'Audio Languages to Keep', 'description' => "Every other tagged language is removed. en covers every English track, and original is the title's original language. Some releases tag English tracks enm, Middle English, which en does not cover, so list enm on its own to keep them."],
        ['key' => 'languages_to_remove', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioLanguage, 'heading' => 'Languages', 'label' => 'Audio Languages to Remove', 'description' => 'Tracks in these languages are removed.'],
        ['key' => 'codecs_to_keep', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioCodec, 'heading' => 'Codecs', 'label' => 'Audio Codecs to Keep', 'description' => 'Tracks in every other codec are removed. A codec picked from the list covers its family, so DTS covers DTS-HD MA and DTS:X. A typed full name such as DTS-HD MA covers only that kind.'],
        ['key' => 'codecs_to_remove', 'type' => 'tag-input', 'suggest' => ValueCatalog::AudioCodec, 'heading' => 'Codecs', 'label' => 'Audio Codecs to Remove', 'description' => 'Tracks in these codecs are removed. A codec picked from the list covers its family, and a typed full name such as TrueHD Atmos covers only that kind.'],
        ['key' => 'min_channels', 'type' => 'number', 'min' => 0, 'max' => 24, 'heading' => 'Channels', 'label' => 'Minimum Channels to Keep', 'unit' => 'channels', 'description' => 'Tracks with fewer channels are removed. 0 keeps every count.'],
        ['key' => 'max_channels', 'type' => 'number', 'min' => 0, 'max' => 24, 'heading' => 'Channels', 'label' => 'Maximum Channels to Keep', 'unit' => 'channels', 'description' => 'Tracks with more channels are removed, so 6 removes 7.1 tracks. 0 keeps every count.'],
        ['key' => 'remove_commentary', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove Commentary Tracks', 'description' => 'Commentary audio tracks are removed.'],
        ['key' => 'remove_audio_description', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove Audio Description Tracks', 'description' => 'Audio tracks with the Visually Impaired (AD) flag are removed.'],
        ['key' => 'remove_untagged', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove Undetermined Audio', 'description' => 'Audio tracks with an undetermined or missing language tag are removed.'],
        [...TrackTaskOption::POSITION_FIELD, 'heading' => 'Positions', 'label' => AudioTrackRemovalSelector::POSITIONS_LABEL, 'description' => 'Only the audio tracks at these positions are removed, counting from 1, or last for the final track. With other removal choices, it narrows what they remove. Leave blank for every position.'],
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
)]
class RemoveAudioTracks extends AbstractTrackRemovalTask implements TaskOptionValidator, ScheduleOptionGuard, TriggerOptionGuard, UsesDetailedMediaInfoInterface
{
    /** The option keys of every removal rule but the positions. */
    private const array RULES_BESIDE_POSITIONS = ['languages_to_keep', 'languages_to_remove', 'codecs_to_keep', 'codecs_to_remove', 'min_channels', 'max_channels', 'remove_commentary', 'remove_audio_description', 'remove_untagged'];

    /** @var list<string> */
    public const array DEFAULT_LANGUAGES_TO_KEEP = [];
    /** @var list<string> */
    public const array DEFAULT_LANGUAGES_TO_REMOVE = [];
    /** @var list<string> */
    public const array DEFAULT_CODECS_TO_KEEP = [];
    /** @var list<string> */
    public const array DEFAULT_CODECS_TO_REMOVE = [];
    public const int DEFAULT_MIN_CHANNELS = 0;
    public const int DEFAULT_MAX_CHANNELS = 0;
    public const bool DEFAULT_REMOVE_COMMENTARY = false;
    public const bool DEFAULT_REMOVE_AUDIO_DESCRIPTION = false;
    public const bool DEFAULT_REMOVE_UNTAGGED = false;

    #[SkipReason(when: 'Every audio track is outside *Audio Languages to Keep*, and the task never leaves a file without audio.')]
    private const string EVERY_TRACK_OUTSIDE_KEEP = 'Every audio track is kept, because each one is outside *Audio Languages to Keep* and a file always keeps at least one audio track';

    #[SkipReason(when: 'The options would remove every audio track, for the reasons the text lists, and the task never leaves a file without audio.')]
    private const string EVERY_TRACK_REMOVED = 'Every audio track is kept, because these rules would remove each one and a file always keeps at least one audio track: {rules}';

    #[\Override]
    protected function streamKind(): StreamKind
    {
        return StreamKind::Audio;
    }

    /**
     * The codec of a track and its role, such as commentary or audio description, which a fast
     * read can leave unknown, as for a DTS-HD Master Audio track it stores as DTS or an AC-3 track
     * whose service kind it did not read. The run names them while one of its options picks the
     * tracks it removes by them, so a fast-read file waits rather than loses the wrong track.
     */
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        $fields = [];
        if (RemovalOptionList::read($this->taskRunOptions->get('codecs_to_keep', self::DEFAULT_CODECS_TO_KEEP)) !== []
            || RemovalOptionList::read($this->taskRunOptions->get('codecs_to_remove', self::DEFAULT_CODECS_TO_REMOVE)) !== []) {
            $fields[] = DetailedMediaInfoField::AudioFormat;
        }
        $rule = TrackTaskOption::rule($this->taskRunOptions);
        if (Cast::toBool($this->taskRunOptions->get('remove_commentary', self::DEFAULT_REMOVE_COMMENTARY))
            || Cast::toBool($this->taskRunOptions->get('remove_audio_description', self::DEFAULT_REMOVE_AUDIO_DESCRIPTION))
            || $rule->requiredRoles !== [] || $rule->excludedRoles !== []) {
            $fields[] = DetailedMediaInfoField::AudioServiceKind;
        }

        return $fields === [] ? DetailedMediaInfoNeed::none() : DetailedMediaInfoNeed::ofEveryTrack(...$fields);
    }

    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it removes a track by its codec or its role, such as commentary, because a fast read can get those wrong.");
    }

    #[\Override]
    protected function select(TrackFileSnapshot $snapshot): TrackRemovalSelection
    {
        return $this->audioSelector->select($snapshot, new AudioTrackRemovalOptions(
            languagesToKeep: RemovalOptionList::read($this->taskRunOptions->get('languages_to_keep', self::DEFAULT_LANGUAGES_TO_KEEP)),
            languagesToRemove: RemovalOptionList::read($this->taskRunOptions->get('languages_to_remove', self::DEFAULT_LANGUAGES_TO_REMOVE)),
            codecsToKeep: RemovalOptionList::read($this->taskRunOptions->get('codecs_to_keep', self::DEFAULT_CODECS_TO_KEEP)),
            codecsToRemove: RemovalOptionList::read($this->taskRunOptions->get('codecs_to_remove', self::DEFAULT_CODECS_TO_REMOVE)),
            minChannels: Cast::toInt($this->taskRunOptions->get('min_channels', self::DEFAULT_MIN_CHANNELS)),
            maxChannels: Cast::toInt($this->taskRunOptions->get('max_channels', self::DEFAULT_MAX_CHANNELS)),
            removeCommentary: Cast::toBool($this->taskRunOptions->get('remove_commentary', self::DEFAULT_REMOVE_COMMENTARY)),
            removeAudioDescription: Cast::toBool($this->taskRunOptions->get('remove_audio_description', self::DEFAULT_REMOVE_AUDIO_DESCRIPTION)),
            positions: TrackTaskOption::rule($this->taskRunOptions)->positions,
            removeUntagged: Cast::toBool($this->taskRunOptions->get('remove_untagged', self::DEFAULT_REMOVE_UNTAGGED)),
        ));
    }

    #[\Override]
    protected function everyTrackRemoved(array $reasons): TaskSkip
    {
        $rules = array_values(array_unique($reasons));

        return $rules === ['Not in Audio Languages to Keep']
            ? TaskSkip::of(self::EVERY_TRACK_OUTSIDE_KEEP)
            : TaskSkip::of(self::EVERY_TRACK_REMOVED, rules: implode('; ', $rules));
    }

    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return self::removesByPositionAlone($options, self::RULES_BESIDE_POSITIONS)
            ? NameMark::fromStars('*Remove Audio Tracks* cannot run on a schedule with ') . NameMark::of(AudioTrackRemovalSelector::POSITIONS_LABEL) . ' as its only rule, because the next audio track moves into that position and each run removes another one.'
            : null;
    }

    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return self::removesByPositionAlone($options, self::RULES_BESIDE_POSITIONS)
            ? NameMark::fromStars('*Remove Audio Tracks* cannot be started by a trigger with ') . NameMark::of(AudioTrackRemovalSelector::POSITIONS_LABEL) . ' as its only rule, because another app calls a trigger again for the same video, and each call removes the audio track that moved into that position.'
            : null;
    }

    #[\Override]
    public static function optionRefusal(array $options): ?string
    {
        $minimum = Cast::toInt($options['min_channels'] ?? self::DEFAULT_MIN_CHANNELS);
        $maximum = Cast::toInt($options['max_channels'] ?? self::DEFAULT_MAX_CHANNELS);
        return $minimum > 0 && $maximum > 0 && $maximum < $minimum
            ? NameMark::fromStars('*Maximum Channels to Keep* cannot be less than *Minimum Channels to Keep* when both options are greater than 0.') : null;
    }
}
