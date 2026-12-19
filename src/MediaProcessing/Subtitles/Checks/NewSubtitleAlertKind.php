<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingKind;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckKind;

/**
 * A kind of alert a row of New Subtitles can show, which the page's Alerts filter chooses, so a
 * person can deal with every subtitle of one kind at once, such as every subtitle whose text
 * reads as another language than its tag.
 *
 * A row can show alerts of several kinds, so {@see maskOf()} gives each row a set of kinds as
 * the bits of one integer, which `runtime.cache_new_subtitle_alerts` keeps and the filter tests
 * in SQL. No Alerts is the row that shows the green check, because nothing on it asks for a
 * look, and a note such as No Language Tag can show beside that check. Not Read is every row
 * whose subtitle Tabularr has not measured, which is also every row nobody has read yet.
 *
 * Each kind keeps its bit when a kind is added, because {@see BIT_ORDER} lists the kinds in the
 * order their bits were given, so the sets already kept still mean what they meant. The menu
 * lists the kinds in the order of the cases.
 */
enum NewSubtitleAlertKind: string
{
    /** The text reads as another language than the subtitle's tag, as "Reads as Romanian". */
    case ReadsAsAnotherLanguage = 'reads_as';

    /** The cleaner would remove cues as advertisements. */
    case AdsFound = 'ads';

    /** Cues that hold an error no correct subtitle holds. */
    case TextErrors = 'text_errors';

    /** Cues that hold a line longer than the wrap length. */
    case LongLines = 'long_lines';

    /** The cues stop early, start after the video, end late, run late against a track inside the video, or name a frame rate speed. */
    case Timing = 'timing';

    /** A check against the audio of the video found that the lines need a sync, or could not line them up. */
    case Speech = 'speech';

    /** No check against the audio of the video has run on the subtitle yet, or its check waits. */
    case AudioNotChecked = 'audio_not_checked';

    /** The cleaner, the checks of the text, or the language check did not run on the subtitle, or the language check could not decide. */
    case NotAllChecked = 'not_all_checked';

    /** The subtitle has so few lines that it may be a forced subtitle nobody marked as one. */
    case MayBeForced = 'may_be_forced';

    /** The subtitle has no lines in a stretch where a track inside the video in its language has many. */
    case LinesMissing = 'lines_missing';

    /** The subtitle names no language, and its text reads as one. */
    case NoLanguageTag = 'no_language_tag';

    /** The row waits again because its video changed or was cut, its file was replaced, or Tabularr changed its timing. */
    case VideoChanged = 'video_changed';

    /** Tabularr has not read the subtitle yet, found no cues in it, could not read its cues, or has no length for its video. */
    case NotRead = 'not_read';

    /** Nothing on the row asks for a look, so it shows the green check. */
    case NoAlerts = 'no_alerts';

    /** The kinds in the order their bits were given, a new kind always last. */
    private const array BIT_ORDER = [
        self::ReadsAsAnotherLanguage,
        self::AdsFound,
        self::TextErrors,
        self::LongLines,
        self::Timing,
        self::NoLanguageTag,
        self::VideoChanged,
        self::NotRead,
        self::NoAlerts,
        self::Speech,
        self::MayBeForced,
        self::LinesMissing,
        self::AudioNotChecked,
        self::NotAllChecked,
    ];

    /** The name of the kind in the Alerts menu. */
    public function label(): string
    {
        return match ($this) {
            self::ReadsAsAnotherLanguage => 'Reads as Another Language',
            self::AdsFound => 'Ads Found',
            self::TextErrors => 'Text Errors',
            self::LongLines => 'Long Lines',
            self::Timing => 'Timing',
            self::Speech => 'Audio Sync',
            self::AudioNotChecked => 'Audio Not Checked',
            self::NotAllChecked => 'Not All Checked',
            self::MayBeForced => 'May Be Forced',
            self::LinesMissing => 'Lines Missing',
            self::NoLanguageTag => 'No Language Tag',
            self::VideoChanged => 'Video Changed',
            self::NotRead => 'Not Read',
            self::NoAlerts => 'No Alerts',
        };
    }

    /** What the menu item's tooltip says the kind holds. */
    public function description(): string
    {
        return match ($this) {
            self::ReadsAsAnotherLanguage => 'Subtitles whose text reads as another language than the one their name or track names.',
            self::AdsFound => 'Subtitles that hold cues the cleaner would remove as advertisements.',
            self::TextErrors => 'Subtitles that hold a text error, such as a character a wrong encoding broke or a letter OCR misread.',
            self::LongLines => 'Subtitles that hold a line longer than the wrap length.',
            self::Timing => 'Subtitles whose cues stop early, start after the video, end late, run late against the subtitle track inside the video, or fit another frame rate.',
            self::Speech => 'Subtitles that a check against the audio of the video found out of sync or could not line up.',
            self::AudioNotChecked => 'Subtitles that no check against the audio of the video has checked yet, with those whose check is still running.',
            self::NotAllChecked => 'Subtitles that the cleaner, the checks for long lines and text errors, or the language check has not checked, with those whose language it could not tell.',
            self::MayBeForced => 'Subtitles that nothing marks as forced but have so few lines that they may be forced subtitles.',
            self::LinesMissing => 'Subtitles with no lines for a minute or more where a subtitle track inside the video in their language has many.',
            self::NoLanguageTag => 'Subtitles that name no language while their text reads as one.',
            self::VideoChanged => 'Subtitles that wait again because their video changed or was cut, their file was replaced, or Tabularr changed their timing.',
            self::NotRead => 'Subtitles Tabularr has not read yet, holds no cues of, cannot read the cues of, or has no video length for.',
            self::NoAlerts => 'Subtitles with nothing that asks for a look, which show the green check.',
        };
    }

    /** The bit of the kind in a row's set of kinds. */
    public function bit(): int
    {
        return 1 << (int) array_search($this, self::BIT_ORDER, true);
    }

    /**
     * The kinds a row shows, as bits: the reason it waits again, then each of its facts. A fact
     * Tabularr has not measured yet, such as a timing comparison that waits for a video's tracks,
     * is Not Read, and the row is No Alerts when it waits for no reason and no fact asks for a
     * look, which is when the row draws the green check. A check against the audio that found
     * the lines out of sync is Audio Sync, and so is one that could not line them up, which
     * confirmed nothing and so takes the green check away. A row with no check against the audio,
     * or whose check waits, is Audio Not Checked, which takes the green check away too, because
     * the green check says that every check ran and found nothing. A check of the text that did
     * not run or could not decide, such as the cleaner on a track whose text is not read yet or
     * a language the check could not tell, is Not All Checked for the same reason.
     */
    public static function maskOf(NewSubtitleReason $reason, SubtitleRowFacts $facts, ?SpeechCheck $speech = null): int
    {
        $mask = $reason === NewSubtitleReason::New ? 0 : self::VideoChanged->bit();
        $quiet = $reason === NewSubtitleReason::New;
        foreach ($facts->facts() as $fact) {
            if ($fact['warns'] || $fact['pending']) {
                $quiet = false;
            }
            $kind = $fact['kind'] === SubtitleRowFacts::NOT_ALL_CHECKED_KIND ? self::NotAllChecked
                : ($fact['pending'] ? self::NotRead : self::ofFact($fact['kind'], $fact['warns'], $fact['notes']));
            if ($kind !== null) {
                $mask |= $kind->bit();
            }
        }

        if (self::speechShows($facts, $speech)) {
            $mask |= self::Speech->bit();
            $quiet = false;
        }
        if ($speech === null || $speech->kind() === SpeechCheckKind::Waiting) {
            // A row the audio has not checked, or whose check may still find a change, is not
            // No Alerts.
            $mask |= self::AudioNotChecked->bit();
            $quiet = false;
        }

        return $quiet ? $mask | self::NoAlerts->bit() : $mask;
    }

    /**
     * Whether the row shows what the check against the audio found. A check that waits or found
     * the lines in sync shows nothing, and neither does a check that found no change beside May be
     * forced, because a subtitle that may be forced has too few lines to line up, which May be
     * forced already says.
     */
    public static function speechShows(SubtitleRowFacts $facts, ?SpeechCheck $speech): bool
    {
        if ($speech === null || !$speech->kind()->asksForALook()) {
            return false;
        }
        if ($speech->kind()->hasChange()) {
            return true;
        }
        foreach ($facts->facts() as $fact) {
            if ($fact['kind'] === SubtitleRowFacts::FORCED_KIND && $fact['warns']) {
                return false;
            }
        }

        return true;
    }

    /**
     * The kind of one fact a row shows, or null for a fact that raises no alert, such as a
     * subtitle that ends with its video.
     */
    private static function ofFact(string $kind, bool $warns, bool $notes): ?self
    {
        return match (true) {
            $kind === SubtitleRowFacts::NOT_READ_KIND,
            $kind === SubtitleTimingKind::NoCues->value,
            $kind === SubtitleTimingKind::Unreadable->value,
            $kind === SubtitleTimingKind::NoVideoLength->value => self::NotRead,
            $kind === SubtitleRowFacts::LANGUAGE_KIND => $warns ? self::ReadsAsAnotherLanguage : ($notes ? self::NoLanguageTag : null),
            !$warns => null,
            $kind === SubtitleRowFacts::CLEAN_KIND => self::AdsFound,
            $kind === SubtitleRowFacts::FORCED_KIND => self::MayBeForced,
            $kind === SubtitleRowFacts::GAP_KIND => self::LinesMissing,
            $kind === SubtitleRowFacts::CHECK_KIND_PREFIX . SubtitleContentCheck::LongLines->value => self::LongLines,
            $kind === SubtitleRowFacts::CHECK_KIND_PREFIX . SubtitleContentCheck::TextErrors->value => self::TextErrors,
            $kind === SubtitleRowFacts::COMPARE_KIND, SubtitleTimingKind::tryFrom($kind) !== null => self::Timing,
            default => null,
        };
    }

    /**
     * The kinds a set of bits holds, in the order of the menu.
     *
     * @return list<self>
     */
    public static function fromMask(int $mask): array
    {
        return array_values(array_filter(self::cases(), static fn(self $kind): bool => ($mask & $kind->bit()) !== 0));
    }
}
