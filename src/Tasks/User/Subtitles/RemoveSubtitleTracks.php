<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\ValueCatalog;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\TriggerOptionGuard;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackRemoval\AbstractTrackRemovalTask;
use App\Tasks\TrackRemoval\RemovalOptionList;
use App\Tasks\TrackRemoval\SubtitleTrackRemovalOptions;
use App\Tasks\TrackRemoval\SubtitleTrackRemovalSelector;
use App\Tasks\TrackRemoval\TrackRemovalSelection;
use App\Tasks\TrackSelection\TrackTaskOption;

/** Removes configured subtitle tracks, including the last subtitle when selected. */
#[Task(
    key: '8ee24614',
    label: 'Remove Subtitle Tracks',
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
    category: 'subtitles',
    icon: 'fa-comment-slash',
    description: 'Subtitle tracks are removed from MKV, MP4, M4V, and MOV files by language, format, and role. Each file keeps its container.',
    notice: ['message' => 'A file can be left with no subtitle tracks.', 'type' => 'warning'],
    requiresOneOf: ['languages_to_keep', 'languages_to_remove', 'formats_to_keep', 'formats_to_remove', 'remove_sdh', 'remove_commentary', 'remove_untagged', TrackTaskOption::POSITIONS],
    defaults: [
        'include_extensions' => ['@video'],
        'languages_to_keep' => self::DEFAULT_LANGUAGES_TO_KEEP,
        'languages_to_remove' => self::DEFAULT_LANGUAGES_TO_REMOVE,
        'formats_to_keep' => self::DEFAULT_FORMATS_TO_KEEP,
        'formats_to_remove' => self::DEFAULT_FORMATS_TO_REMOVE,
        'keep_forced' => self::DEFAULT_KEEP_FORCED,
        'remove_sdh' => self::DEFAULT_REMOVE_SDH,
        'remove_commentary' => self::DEFAULT_REMOVE_COMMENTARY,
        'remove_untagged' => self::DEFAULT_REMOVE_UNTAGGED,
        ...TrackTaskOption::POSITION_DEFAULTS,
    ],
    optionsSchema: [
        ['key' => 'languages_to_keep', 'type' => 'tag-input', 'suggest' => ValueCatalog::SubtitleLanguage, 'heading' => 'Languages', 'label' => 'Subtitle Languages to Keep', 'description' => "Every other tagged language is removed. original is the title's original language."],
        ['key' => 'languages_to_remove', 'type' => 'tag-input', 'suggest' => ValueCatalog::SubtitleLanguage, 'heading' => 'Languages', 'label' => 'Subtitle Languages to Remove', 'description' => 'Tracks in these languages are removed.'],
        ['key' => 'formats_to_keep', 'type' => 'tag-input', 'suggest' => ValueCatalog::SubtitleFormat, 'heading' => 'Formats', 'label' => 'Subtitle Formats to Keep', 'description' => 'Every other format is removed, so SRT alone removes PGS and VobSub.'],
        ['key' => 'formats_to_remove', 'type' => 'tag-input', 'suggest' => ValueCatalog::SubtitleFormat, 'heading' => 'Formats', 'label' => 'Subtitle Formats to Remove', 'description' => 'Tracks in these formats are removed.'],
        ['key' => 'keep_forced', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Keep Forced Subtitles', 'description' => 'Forced tracks bypass the language lists, because they translate signs and foreign lines in the audio. Format lists and track types still apply.'],
        ['key' => 'remove_sdh', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove SDH Subtitles', 'description' => 'SDH subtitle tracks are removed.'],
        ['key' => 'remove_commentary', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove Commentary Subtitles', 'description' => 'Commentary subtitle tracks are removed.'],
        ['key' => 'remove_untagged', 'type' => 'checkbox', 'heading' => 'Track Types', 'label' => 'Remove Undetermined Subtitles', 'description' => 'Subtitle tracks with an undetermined or missing language tag are removed.'],
        [...TrackTaskOption::POSITION_FIELD, 'heading' => 'Positions', 'label' => SubtitleTrackRemovalSelector::POSITIONS_LABEL, 'description' => 'Only the subtitle tracks at these positions are removed, counting from 1, or last for the final track. With other removal choices, it narrows what they remove. Leave blank for every position.'],
    ],
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::MP4_M4V_MOV => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    removesTracks: true,
)]
class RemoveSubtitleTracks extends AbstractTrackRemovalTask implements ScheduleOptionGuard, TriggerOptionGuard
{
    /** The option keys of every removal rule but the positions. */
    private const array RULES_BESIDE_POSITIONS = ['languages_to_keep', 'languages_to_remove', 'formats_to_keep', 'formats_to_remove', 'remove_sdh', 'remove_commentary', 'remove_untagged'];

    /** @var list<string> */
    public const array DEFAULT_LANGUAGES_TO_KEEP = [];
    /** @var list<string> */
    public const array DEFAULT_LANGUAGES_TO_REMOVE = [];
    /** @var list<string> */
    public const array DEFAULT_FORMATS_TO_KEEP = [];
    /** @var list<string> */
    public const array DEFAULT_FORMATS_TO_REMOVE = [];
    public const bool DEFAULT_KEEP_FORCED = false;
    public const bool DEFAULT_REMOVE_SDH = false;
    public const bool DEFAULT_REMOVE_COMMENTARY = false;
    public const bool DEFAULT_REMOVE_UNTAGGED = false;

    #[\Override]
    protected function streamKind(): StreamKind
    {
        return StreamKind::Text;
    }

    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return self::removesByPositionAlone($options, self::RULES_BESIDE_POSITIONS)
            ? NameMark::fromStars('*Remove Subtitle Tracks* cannot run on a schedule with ') . NameMark::of(SubtitleTrackRemovalSelector::POSITIONS_LABEL) . ' as its only rule, because the next subtitle track moves into that position and each run removes another one.'
            : null;
    }

    #[\Override]
    public static function triggerOptionRefusal(array $options): ?string
    {
        return self::removesByPositionAlone($options, self::RULES_BESIDE_POSITIONS)
            ? NameMark::fromStars('*Remove Subtitle Tracks* cannot be started by a trigger with ') . NameMark::of(SubtitleTrackRemovalSelector::POSITIONS_LABEL) . ' as its only rule, because another app calls a trigger again for the same video, and each call removes the subtitle track that moved into that position.'
            : null;
    }

    #[\Override]
    protected function select(TrackFileSnapshot $snapshot): TrackRemovalSelection
    {
        return $this->subtitleSelector->select($snapshot, new SubtitleTrackRemovalOptions(
            languagesToKeep: RemovalOptionList::read($this->taskRunOptions->get('languages_to_keep', self::DEFAULT_LANGUAGES_TO_KEEP)),
            languagesToRemove: RemovalOptionList::read($this->taskRunOptions->get('languages_to_remove', self::DEFAULT_LANGUAGES_TO_REMOVE)),
            formatsToKeep: RemovalOptionList::read($this->taskRunOptions->get('formats_to_keep', self::DEFAULT_FORMATS_TO_KEEP), true),
            formatsToRemove: RemovalOptionList::read($this->taskRunOptions->get('formats_to_remove', self::DEFAULT_FORMATS_TO_REMOVE), true),
            keepForced: Cast::toBool($this->taskRunOptions->get('keep_forced', self::DEFAULT_KEEP_FORCED)),
            removeSdh: Cast::toBool($this->taskRunOptions->get('remove_sdh', self::DEFAULT_REMOVE_SDH)),
            removeCommentary: Cast::toBool($this->taskRunOptions->get('remove_commentary', self::DEFAULT_REMOVE_COMMENTARY)),
            positions: TrackTaskOption::rule($this->taskRunOptions)->positions,
            removeUntagged: Cast::toBool($this->taskRunOptions->get('remove_untagged', self::DEFAULT_REMOVE_UNTAGGED)),
        ));
    }
}
