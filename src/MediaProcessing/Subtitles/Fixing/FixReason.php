<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\NameMark;

/**
 * Why a fix changed a cue, one case per step of the fix that can change one.
 *
 * A case with an option names the Fix Subtitle Files option that runs its step, and its label is
 * that option's label, so the Fix preview points at the switch to turn. `FixReasonTest` pins
 * every label against the task's schema. Two steps have no Fix Subtitle Files option: the
 * overlap removal that Fix Embedded Subtitles turns on for an MP4, and a cue the fixer cannot
 * read.
 */
enum FixReason: string
{
    case Cleaned = 'clean_first';
    case Unparsed = 'unparsed';
    case TextNormalized = 'normalized';
    case TextRestyled = 'restyle_text';
    case ParenthesesToSdh = 'parenthesis_to_sdh';
    case ItalicsToSdh = 'italics_to_sdh';
    case TranslatorNotesRemoved = 'remove_translator_notes';
    case ChineseCharactersRemoved = 'remove_chinese_characters';
    case EqualsToNotes = 'equals_to_notes';
    case OtherLyricMarkers = 'other_lyric_markers';
    case LyricsSeparated = 'split_music_lines';
    case SdhSeparated = 'split_sdh_lines';
    case DuplicatesMerged = 'merge_repeating_lines';
    case OverlapsMerged = 'merge_overlapping';
    case FastLinesMerged = 'merge_too_fast';
    case LyricsMovedUp = 'move_lyrics_up';
    case SdhMovedUp = 'move_sdh_up';
    case UncrowdedLowered = 'bring_uncrowded_down';
    case DurationLimited = 'shorten_long_duration';
    case ShortCuesExtended = 'extend_short_lines';
    case TimingRepaired = 'repair_timing';
    case OverlapsRemoved = 'overlaps_removed';
    case LongLinesSplit = 'split_long_lines';
    case LongLinesWrapped = 'break_long_lines';
    case ShortLinesUnwrapped = 'join_short_lines';
    case EmptyRemoved = 'empty_removed';

    /** The plugin each step runs as, keyed by the short class name `SrtFile` runs it by. */
    private const array PLUGIN_REASONS = [
        'FixMusic' => 'split_music_lines',
        'FixSdh' => 'split_sdh_lines',
        'MergeRepeatingLines' => 'merge_repeating_lines',
        'MergeOverlapping' => 'merge_overlapping',
        'MergeTooFast' => 'merge_too_fast',
        'MoveMusicUp' => 'move_lyrics_up',
        'MoveSdhUp' => 'move_sdh_up',
        'MoveUncrowdedDown' => 'bring_uncrowded_down',
        'ShortenLongDuration' => 'shorten_long_duration',
        'ModifyTimes' => 'extend_short_lines',
        'RepairTiming' => 'repair_timing',
        'RepairOverlappingLyrics' => 'repair_timing',
        'RemoveOverlaps' => 'overlaps_removed',
        'SplitLines' => 'split_long_lines',
        'BreakLines' => 'break_long_lines',
        'UnBreakLines' => 'join_short_lines',
    ];

    /** The reason a plugin's changes carry, or null for a plugin that changes no cue. */
    public static function forPlugin(string $shortClassName): ?self
    {
        $value = self::PLUGIN_REASONS[$shortClassName] ?? null;

        return $value === null ? null : self::from($value);
    }

    /** The Fix Subtitle Files option that runs this step, or null when no option does. */
    public function optionKey(): ?string
    {
        return match ($this) {
            self::Unparsed, self::OverlapsRemoved => null,
            self::TextNormalized => 'normalize_text',
            self::EmptyRemoved => 'modify_lines',
            default => $this->value,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Cleaned => 'Subtitle Cleaning',
            self::Unparsed => 'Unreadable Cue',
            self::TextNormalized => 'Repair Text Errors',
            self::TextRestyled => 'Restyle Punctuation and Capitals',
            self::ParenthesesToSdh => 'Treat Parentheses as SDH',
            self::ItalicsToSdh => 'Treat Italics as SDH',
            self::TranslatorNotesRemoved => 'Remove Translator Notes',
            self::ChineseCharactersRemoved => 'Remove Chinese Characters',
            self::EqualsToNotes => 'Convert Equals-Sign Lyrics',
            self::OtherLyricMarkers => 'Convert Symbol Lyric Markers',
            self::LyricsSeparated => 'Separate Lyrics',
            self::SdhSeparated => 'Separate SDH Cues',
            self::DuplicatesMerged => 'Merge Duplicate Cues',
            self::OverlapsMerged => 'Merge Overlapping Cues',
            self::FastLinesMerged => 'Merge Fast Cues',
            self::LyricsMovedUp => 'Move Lyrics to Top',
            self::SdhMovedUp => 'Move SDH to Top',
            self::UncrowdedLowered => 'Lower Uncrowded Cues',
            self::DurationLimited => 'Limit Cue Duration',
            self::ShortCuesExtended => 'Extend Short Cues',
            self::TimingRepaired => 'Repair Timing Mistakes',
            self::OverlapsRemoved => 'Overlap Removal',
            self::LongLinesSplit => 'Split Long Cues',
            self::LongLinesWrapped => 'Wrap Long Lines',
            self::ShortLinesUnwrapped => 'Unwrap Short Lines',
            self::EmptyRemoved => 'Empty Cue Removal',
        };
    }

    /**
     * What the step did to a cue, as one sentence that names its option first, for a change no
     * {@see FixRule} names, such as a merge or a retime. A text option's sentence stands for its
     * rules when none was recorded.
     */
    public function sentence(): string
    {
        return $this->label() . ' ' . match ($this) {
            self::Cleaned => NameMark::fromStars('corrected the text of the cue or removed it, as *Clean Subtitle Files* does'),
            self::Unparsed => 'left out a cue the fixer could not read',
            self::TextNormalized => 'repaired a mistake in the text of the cue',
            self::TextRestyled => 'rewrote the punctuation, the capitals, or the spaces of the cue',
            self::ParenthesesToSdh => 'wrote a line in parentheses as a sound description in brackets',
            self::ItalicsToSdh => 'wrote the italic text as a sound description in brackets',
            self::TranslatorNotesRemoved => 'removed a translator\'s note in parentheses',
            self::ChineseCharactersRemoved => 'removed the Chinese characters',
            self::EqualsToNotes => 'wrote the equals signs around a lyric as music notes',
            self::OtherLyricMarkers => 'wrote the symbols around a lyric, such as # or *, as music notes',
            self::LyricsSeparated => 'moved the lyrics that shared the cue with dialogue to a cue of their own',
            self::SdhSeparated => 'moved the sound description that shared the cue with dialogue to a cue of its own',
            self::DuplicatesMerged => 'merged the cue with a nearby cue that repeats its text',
            self::OverlapsMerged => 'merged lines of dialogue that overlap into one cue',
            self::FastLinesMerged => 'merged nearby cues that read too fast, to give their text more time',
            self::LyricsMovedUp => 'moved the lyrics to the top of the screen, because they would crowd the dialogue',
            self::SdhMovedUp => 'moved the sound description to the top of the screen, because it would crowd the dialogue',
            self::UncrowdedLowered => 'moved a cue at the top of the screen to the bottom, because nothing else is shown with it',
            self::DurationLimited => 'ended the cue earlier, because it stayed on screen longer than the maximum cue duration',
            self::ShortCuesExtended => 'ended the cue later, so it stays on screen longer',
            self::TimingRepaired => 'changed when the cue starts or ends, because it was out of order, ended before it started, or ran into the next cue',
            self::OverlapsRemoved => 'changed the cues that overlap, because an MP4 shows one cue at a time',
            self::LongLinesSplit => 'split a long cue into cues that follow each other',
            self::LongLinesWrapped => 'wrapped a line longer than the wrap length at a natural break',
            self::ShortLinesUnwrapped => 'joined the short rows of the cue into one row',
            self::EmptyRemoved => 'removed the cue, because no text was left in it',
        } . '.';
    }

    public function kind(): FixChangeKind
    {
        return match ($this) {
            self::Cleaned => FixChangeKind::Cleaned,
            self::Unparsed, self::EmptyRemoved => FixChangeKind::Removed,
            self::LyricsSeparated, self::SdhSeparated, self::LongLinesSplit => FixChangeKind::Split,
            self::DuplicatesMerged, self::OverlapsMerged, self::FastLinesMerged => FixChangeKind::Merged,
            self::LyricsMovedUp, self::SdhMovedUp, self::UncrowdedLowered => FixChangeKind::Moved,
            self::DurationLimited, self::ShortCuesExtended, self::TimingRepaired, self::OverlapsRemoved => FixChangeKind::Retimed,
            self::LongLinesWrapped, self::ShortLinesUnwrapped => FixChangeKind::Wrapped,
            self::TextNormalized, self::TextRestyled, self::ParenthesesToSdh, self::ItalicsToSdh, self::TranslatorNotesRemoved,
            self::ChineseCharactersRemoved, self::EqualsToNotes, self::OtherLyricMarkers => FixChangeKind::Rewritten,
        };
    }
}
