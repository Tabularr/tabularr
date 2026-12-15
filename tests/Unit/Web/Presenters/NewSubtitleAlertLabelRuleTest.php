<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGap;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineGaps;
use App\MediaProcessing\Subtitles\Facts\SubtitleRowFacts;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;
use App\MediaProcessing\Subtitles\Facts\SubtitleTimingFit;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckWords;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;
use App\Web\Presenters\NewSubtitleRowText;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\Subtitles\SubtitleTextLanguages;

/**
 * Every label the Alerts column of New Subtitles can show follows CODING_STANDARDS "Alert
 * labels": sentence case, at most three words, and at most 20 characters, with its whole sentence
 * in the tooltip alone. A label past the limit ran over the row's buttons, so the rule is held
 * here for each source of a label, over the spans, the speeds, and the language names a label
 * can carry.
 */
final class NewSubtitleAlertLabelRuleTest extends TestCase
{
    private const int MAX_CHARACTERS = 20;
    private const int MAX_WORDS = 3;

    /**
     * A number with its unit, a count with its noun, or the pair of frame rates of a speed, reads
     * as one word of a label.
     */
    private const string AMOUNT = '/\d[\d.,]*(?:%| (?:s|min|h|parts)\b)?(?: \d+ s\b)?(?: to \d[\d.]*)?/';

    public function testEveryAlertLabelFollowsTheRule(): void
    {
        $labels = self::labels();
        self::assertGreaterThan(200, count($labels), 'The sweep reaches every source of a label.');
        foreach ($labels as $label => $proper) {
            $label = (string) $label;
            self::assertLessThanOrEqual(self::MAX_CHARACTERS, mb_strlen($label), '"' . $label . '" is longer than ' . self::MAX_CHARACTERS . ' characters.');
            $words = preg_split('/\s+/', trim((string) preg_replace(self::AMOUNT, 'N', $label))) ?: [];
            self::assertLessThanOrEqual(self::MAX_WORDS, count($words), '"' . $label . '" has more than ' . self::MAX_WORDS . ' words.');
            self::assertMatchesRegularExpression('/^\p{Lu}/u', $label, '"' . $label . '" starts with a capital letter.');
            self::assertDoesNotMatchRegularExpression('/[.!?:]$/', $label, '"' . $label . '" ends without punctuation.');
            foreach (array_slice($words, 1) as $word) {
                if ($word !== 'N' && !in_array($word, $proper, true)) {
                    self::assertSame(mb_strtolower($word), $word, '"' . $label . '" is in sentence case.');
                }
            }
        }
    }

    /** The rule's own examples pass, and a label of the kind the rule replaced fails on its length. */
    public function testTheRuleCountsANumberWithItsUnitAsOneWord(): void
    {
        foreach (['Ends 3 s late', 'Ends 9 min 59 s late', 'Speed 23.976 to 25', 'Stops at 79%', 'Runs 1.4 s early', 'Lines missing 1.7 h', 'Lines in 12 parts'] as $label) {
            self::assertLessThanOrEqual(self::MAX_WORDS, count(preg_split('/\s+/', (string) preg_replace(self::AMOUNT, 'N', $label)) ?: []), $label);
        }
        self::assertGreaterThan(self::MAX_CHARACTERS, mb_strlen('Nothing to compare the timing with'));
    }

    /**
     * Every label with the proper names it may hold in capitals.
     *
     * @return array<string, list<string>>
     */
    private static function labels(): array
    {
        $labels = [SubtitleRowFacts::NOT_READ_LABEL => []];
        foreach (NewSubtitleReason::cases() as $reason) {
            if ($reason !== NewSubtitleReason::New) {
                $labels[NewSubtitleRowText::reasonLabel($reason)] = [];
            }
        }
        foreach (SubtitleContentCheck::cases() as $check) {
            $labels[$check->label()] = [];
        }
        foreach ([null, 0, 1, 1234] as $removals) {
            $labels[(new SubtitleContentFacts(10, 0, 1000, $removals, '', ''))->cleanLabel()] = [];
        }

        // The measure against the video's length: unreadable, empty, no length, and last cues from far before to far after the end.
        $hour = 3_600_000;
        $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(0, null, null, null, '', 'It is not text.'), $hour, 25.0)->label] = [];
        $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(0, null, null, 0, '', ''), $hour, 25.0)->label] = [];
        $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(5, 0, 1000, 0, '', ''), null, null)->label] = [];
        $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(5, $hour * 2, $hour * 3, 0, '', ''), $hour, 25.0)->label] = [];
        foreach ([24.0, 25.0, 23.976, null] as $fps) {
            foreach ([true, false] as $wholeVideo) {
                for ($last = 60_000; $last <= $hour * 6; $last += 37_123) {
                    $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(5, 1000, $last, 0, '', ''), $hour, $fps, $wholeVideo)->label] = [];
                }
                for ($over = 10_500; $over <= 700_000; $over += 997) {
                    $labels[SubtitleTimingFit::measure(new SubtitleContentFacts(5, 1000, $hour + $over, 0, '', ''), $hour, $fps, $wholeVideo)->label] = [];
                }
            }
        }

        // The comparison with a track inside the video: each status, every speed, and offsets from a third of a second to hours.
        $reference = 'the English subtitle inside the video';
        $labels[SubtitleComparison::pending()->label()] = [];
        $labels[SubtitleComparison::waiting($reference)->label()] = [];
        $labels[SubtitleComparison::of(new SubtitleTimingMatch(false, null, 0, SubtitleSpeed::None, 0, 3, 3, 0.0), $reference, 'k', 5)->label()] = [];
        $labels[SubtitleComparison::of(new SubtitleTimingMatch(false, SubtitleTimingMethod::Text, 0, SubtitleSpeed::None, 10, 300, 300, 0.1), $reference, 'k', 5)->label()] = [];
        foreach (SubtitleSpeed::cases() as $speed) {
            // A speed's label is the name of its option in Basic Sync, which Custom keeps its capital in.
            $labels[SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, $speed, 300, 320, 330, 0.9), $reference, 'k', 5)->label()] = ['Custom'];
        }
        for ($offset = 100; $offset <= $hour * 3; $offset = (int) ($offset * 1.07) + 13) {
            foreach ([$offset, -$offset] as $signed) {
                $labels[SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, $signed, SubtitleSpeed::None, 300, 320, 330, 0.9), $reference, 'k', 5)->label()] = [];
            }
        }

        // A subtitle that may be forced, and stretches without lines from a minute to hours, alone and together.
        $found = SubtitleComparison::of(new SubtitleTimingMatch(true, SubtitleTimingMethod::Text, 0, SubtitleSpeed::None, 300, 320, 330, 0.9), $reference, 'k', 5);
        $counted = static fn(SubtitleLineCounts $lines): array => SubtitleRowFacts::describe(new SubtitleContentFacts(400, 1_000, $hour * 2, 0, '', ''), $hour * 2, 23.976, comparison: $found->withLines($lines), language: SubtitleTextLanguages::english())->facts();
        foreach ([...$counted(new SubtitleLineCounts(5, 900)), ...$counted(new SubtitleLineCounts(5, null))] as $fact) {
            $labels[$fact['label']] = [];
        }
        for ($length = SubtitleLineGaps::MIN_GAP_MS; $length <= $hour * 6; $length = (int) ($length * 1.13) + 7) {
            foreach ([[new SubtitleLineGap(0, $length, 20)], [new SubtitleLineGap(0, $length, 20), new SubtitleLineGap($length + 9_000, $length * 2 + 9_000, 25)]] as $gaps) {
                foreach ($counted(new SubtitleLineCounts(900, 920, $gaps)) as $fact) {
                    $labels[$fact['label']] = [];
                }
            }
        }

        // The language the text reads as, for short names, long names, names of two words, and no name.
        foreach (['Spanish', 'English', 'Portuguese', 'Indonesian', 'Scottish Gaelic', 'Norwegian Bokmål', 'Serbo-Croatian', 'Azerbaijani', ''] as $name) {
            foreach ([LanguageTagVerdict::Mislabeled, LanguageTagVerdict::Untagged] as $verdict) {
                $labels[(new SubtitleTextLanguage($verdict, 'English', $name))->label()] = [$name];
            }
        }
        // The check against the audio: a whole shift either way from a tenth of a second to five
        // minutes, a drift, every speed, changes in parts, and every refusal.
        for ($ms = 100; $ms <= 300_000; $ms = (int) ($ms * 1.17) + 13) {
            $labels[SpeechCheckWords::label(SpeechCheckExamples::late($ms))] = [];
            $labels[SpeechCheckWords::label(SpeechCheckExamples::lined([SubtitleSyncPart::everyLine(1.0, $ms)]))] = [];
            $labels[SpeechCheckWords::label(SpeechCheckExamples::lined([SubtitleSyncPart::everyLine(1.0 + $ms / 1_000_000, 0)]))] = [];
        }
        foreach (SubtitleSpeed::cases() as $speed) {
            $labels[SpeechCheckWords::label(SpeechCheckExamples::lined([SubtitleSyncPart::everyLine($speed->factor(1.0), 0)]))] = [];
        }
        for ($count = 2; $count <= 40; $count++) {
            $labels[SpeechCheckWords::label(SpeechCheckExamples::lined(array_map(static fn(int $i): SubtitleSyncPart => SubtitleSyncPart::range($i * 10 + 1, $i * 10 + 10, 1.0, $i * 1_000), range(0, $count - 1))))] = [];
        }
        foreach (SpeechRefusal::cases() as $refusal) {
            $labels[SpeechCheckWords::label(SpeechCheckExamples::refused($refusal))] = [];
        }

        unset($labels['']);

        return $labels;
    }
}
