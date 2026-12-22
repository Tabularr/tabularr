<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

/** Owns issue severity, blocking policy, titles, and stable presentation order. */
enum TrackIssueCode: string
{
    case NoTracks = 'no_tracks';
    case LastVideoRemoved = 'last_video_removed';
    case LastAudioRemoved = 'last_audio_removed';
    case Mp4DefaultsCleared = 'mp4_defaults_cleared';
    case MovCannotHold = 'mov_cannot_hold';
    case LanguageNotKnown = 'language_not_known';
    case InvalidPlan = 'invalid_plan';
    case StaleIdentity = 'stale_identity';
    case ProjectionUnavailable = 'projection_unavailable';
    case ChecksUnavailable = 'checks_unavailable';
    case PresetFileSkipped = 'preset_file_skipped';
    case PresetAllSkipped = 'preset_all_skipped';
    case PresetNoneMatchedKeptAll = 'preset_none_matched_kept_all';
    case PresetNoneMatchedRemoved = 'preset_none_matched_removed';
    case PresetMinimumKept = 'preset_minimum_kept';
    case PresetKeepListEmpty = 'preset_keep_list_empty';
    case RuleValueUnreadable = 'rule_value_unreadable';
    case StreamOrderFallback = 'stream_order_fallback';
    case OriginalLanguageUnknown = 'original_language_unknown';
    case NoDefaultMatch = 'no_default_match';
    case TrackOrder = 'track_order';
    case ForcedCueRatio = 'forced_cue_ratio';
    case SparseFullSubtitle = 'sparse_full_subtitle';
    case CompetingDefaults = 'competing_defaults';
    case TitleFlagConflict = 'title_flag_conflict';
    case OnlySpecialAudio = 'only_special_audio';
    case LastFullSubtitleRemoved = 'last_full_subtitle_removed';
    case LastForcedSubtitleRemoved = 'last_forced_subtitle_removed';
    case UnknownTrackLanguage = 'unknown_track_language';
    case DisabledSelectionTrack = 'disabled_selection_track';
    case CompetingForcedSubtitles = 'competing_forced_subtitles';
    case DuplicateSubtitleContent = 'duplicate_subtitle_content';
    case SubtitleOutsideVideo = 'subtitle_outside_video';
    case SubtitleLanguageMismatch = 'subtitle_language_mismatch';
    case ForcedFullDialogue = 'forced_full_dialogue';

    public function blocking(): TrackIssueBlocking
    {
        return match ($this) {
            self::NoTracks, self::LastVideoRemoved, self::LastAudioRemoved, self::InvalidPlan, self::StaleIdentity, self::LanguageNotKnown => TrackIssueBlocking::Hard,
            default => TrackIssueBlocking::None,
        };
    }

    public function severity(): TrackIssueSeverity
    {
        return $this->blocking() === TrackIssueBlocking::Hard ? TrackIssueSeverity::Error : TrackIssueSeverity::Warning;
    }

    public function title(): string
    {
        return match ($this) {
            self::NoTracks => 'No tracks kept',
            self::LastVideoRemoved => 'No video track',
            self::LastAudioRemoved => 'No audio track',
            self::Mp4DefaultsCleared => 'MP4 defaults cleared',
            self::MovCannotHold => 'Format cannot hold the edit',
            self::LanguageNotKnown => 'Unknown language',
            self::InvalidPlan => 'Invalid track order',
            self::StaleIdentity => 'Changed file',
            self::ProjectionUnavailable => 'Track checks unavailable',
            self::ChecksUnavailable => 'Issue checks unavailable',
            self::PresetFileSkipped => 'Skipped by preset',
            self::PresetAllSkipped => 'Every file skipped',
            self::PresetNoneMatchedKeptAll => 'No preset match',
            self::PresetNoneMatchedRemoved => 'Unmatched subtitles removed',
            self::PresetMinimumKept => 'Minimum tracks kept',
            self::PresetKeepListEmpty => 'No language listed',
            self::RuleValueUnreadable => 'Unreadable rule value',
            self::StreamOrderFallback => 'Missing stream order',
            self::OriginalLanguageUnknown => 'Unknown original language',
            self::NoDefaultMatch => 'No default match',
            self::TrackOrder => 'Unusual track order',
            self::ForcedCueRatio => 'Large forced subtitle',
            self::SparseFullSubtitle => 'Sparse subtitle',
            self::CompetingDefaults => 'Competing defaults',
            self::TitleFlagConflict => 'Title and flag mismatch',
            self::OnlySpecialAudio => 'No regular audio',
            self::LastFullSubtitleRemoved => 'Full subtitles removed',
            self::LastForcedSubtitleRemoved => 'Forced subtitles removed',
            self::UnknownTrackLanguage => 'Missing language',
            self::DisabledSelectionTrack => 'Disabled flagged track',
            self::CompetingForcedSubtitles => 'Competing forced subtitles',
            self::DuplicateSubtitleContent => 'Duplicate subtitles',
            self::SubtitleOutsideVideo => 'Cues after the video',
            self::SubtitleLanguageMismatch => 'Language mismatch',
            self::ForcedFullDialogue => 'Full dialogue in forced subtitle',
        };
    }

    public function priority(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
