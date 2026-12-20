<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackSelection\TrackSelectionRule;
use App\Tasks\TrackSelection\TrackSelector;

/** Selects subtitles while forced tracks bypass only the language rules. */
final class SubtitleTrackRemovalSelector
{
    /** The name Remove Subtitle Tracks gives the positions option. */
    public const string POSITIONS_LABEL = 'Subtitle Positions to Remove';

    /** Why a track no removal option names stays, in the words its note gives. */
    private const string NOTHING_REMOVES_IT = 'no removal option names it';

    public function __construct(private readonly TrackRemovalLanguages $languages, private readonly TrackRoleDetector $roles, private readonly TrackSelector $selector) {}

    public function select(TrackFileSnapshot $file, SubtitleTrackRemovalOptions $options): TrackRemovalSelection
    {
        $removed = [];
        $details = [];
        $kindCount = count(array_filter($file->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Text));
        $rule = new TrackSelectionRule(positions: $options->positions);
        $hasRemovalRules = $options->languagesToKeep !== [] || $options->languagesToRemove !== []
            || $options->formatsToKeep !== [] || $options->formatsToRemove !== []
            || $options->removeSdh || $options->removeCommentary || $options->removeUntagged;
        foreach ($file->tracks as $track) {
            if ($track->streamKind !== StreamKind::Text) {
                continue;
            }
            [$reason, $because] = $this->reason($track, $file->originalLanguage, $options) ?? [null, null];
            $position = $this->selector->match($track, $kindCount, $rule, positionsLabel: self::POSITIONS_LABEL);
            if (!$position->selected) {
                $reason = null;
                $because = null;
            } elseif ($options->positions !== [] && (!$hasRemovalRules || $reason !== null)) {
                $reason = $reason === null ? $position->reason : $reason . '; ' . $position->reason;
                $because = $because === null ? $position->because : $because . ' and ' . $position->because;
            }
            $name = $this->selector->trackName($track, 'subtitle', strtoupper(SubtitleFormat::fromMediaInfo($track->format, $track->codecId)->value));
            $details[] = FileReportDetail::text(TrackSelector::note(
                $name,
                $reason !== null,
                $because ?? ($position->selected ? $this->keptBecause($track, $file->originalLanguage, $options) ?? self::NOTHING_REMOVES_IT : $position->because),
                ' to remove',
            ));
            if ($reason !== null) {
                $removed[] = new TrackRemovalMatch($track, $reason, $name, $because ?? '');
            }
        }
        return new TrackRemovalSelection(
            $removed,
            $this->languages->notice($options->languagesToKeep, $options->languagesToRemove, $file->originalLanguage),
            $details,
            $this->languages->keepNeedsMissingOriginal($options->languagesToKeep, $file->originalLanguage),
        );
    }

    /**
     * Each setting that keeps a track no rule removes, in the words its note gives, as in "its
     * format, SRT, is in Subtitle Formats to Keep", or null when no setting names the track. A
     * forced track the language lists would remove names Keep Forced Subtitles instead.
     */
    private function keptBecause(TrackSnapshot $track, string $original, SubtitleTrackRemovalOptions $options): ?string
    {
        $because = [];
        if (TrackRemovalLanguages::isUntagged($track->rawLanguage)) {
            $because[] = NameMark::fromStars('it has no language, and *Remove Undetermined Subtitles* is off');
        } elseif ($options->keepForced && $this->roles->isForced($track) && (
            ($options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original))
            || $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original)
        )) {
            $because[] = NameMark::fromStars('it is a forced track, and *Keep Forced Subtitles* is on');
        } elseif ($options->languagesToKeep !== []) {
            $name = $this->selector->languageName($track->rawLanguage);
            $because[] = $this->languages->keptBy($track->rawLanguage, $name !== '' ? $name : trim($track->rawLanguage), $options->languagesToKeep, $original, 'Subtitle Languages to Keep');
        }
        $format = SubtitleFormat::fromMediaInfo($track->format, $track->codecId)->value;
        if ($options->formatsToKeep !== [] && in_array($format, $options->formatsToKeep, true)) {
            $because[] = 'its format, ' . strtoupper($format) . NameMark::fromStars(', is in *Subtitle Formats to Keep*');
        }
        $because = array_values(array_filter($because, static fn(?string $clause): bool => $clause !== null));

        return $because === [] ? null : ListWords::joined($because);
    }

    /**
     * The first rule that removes the track, as the option it names and in plain words, or null
     * when no rule removes it.
     *
     * @return array{string, string}|null
     */
    private function reason(TrackSnapshot $track, string $original, SubtitleTrackRemovalOptions $options): ?array
    {
        $languageApplies = !TrackRemovalLanguages::isUntagged($track->rawLanguage) && !($options->keepForced && $this->roles->isForced($track));
        $format = SubtitleFormat::fromMediaInfo($track->format, $track->codecId)->value;
        $languageName = $this->selector->languageName($track->rawLanguage);
        $language = 'its language, ' . ($languageName !== '' ? $languageName : trim($track->rawLanguage)) . ', is ';
        $formatIs = 'its format, ' . strtoupper($format) . ', is ';
        return match (true) {
            $languageApplies && $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original) => ['In Subtitle Languages to Remove', $language . 'in Subtitle Languages to Remove'],
            in_array($format, $options->formatsToRemove, true) => ['In Subtitle Formats to Remove', $formatIs . 'in Subtitle Formats to Remove'],
            $languageApplies && $options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original) => ['Not in Subtitle Languages to Keep', $language . 'not in Subtitle Languages to Keep'],
            $options->formatsToKeep !== [] && !in_array($format, $options->formatsToKeep, true) => ['Not in Subtitle Formats to Keep', $formatIs . 'not in Subtitle Formats to Keep'],
            $options->removeSdh && $this->roles->isSdh($track) => ['SDH', NameMark::fromStars('it is an SDH track, which *Remove SDH Subtitles* removes')],
            $options->removeCommentary && $this->roles->isCommentary($track) => ['Commentary', NameMark::fromStars('it is a commentary track, which *Remove Commentary Subtitles* removes')],
            $options->removeUntagged && TrackRemovalLanguages::isUntagged($track->rawLanguage) => ['Undetermined', NameMark::fromStars('it has no language, and *Remove Undetermined Subtitles* is on')],
            default => null,
        };
    }
}
