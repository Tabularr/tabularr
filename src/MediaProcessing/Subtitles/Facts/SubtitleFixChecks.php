<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;

/**
 * Counts, for the New Subtitles page, the cues of a subtitle that Fix Subtitles would change for
 * each reason the page raises an alert for.
 *
 * It runs the fixer's preview once, with every option of Fix Subtitle Files turned off except
 * those in {@see OPTIONS}, and counts each cue of a changed group once for each check that one of
 * the group's reasons counts toward, through {@see REASONS}. Wrap Long Lines runs with Keep Line
 * Breaks on, so a cue counts only when one of its lines is longer than the wrap length, and a cue
 * the fixer would only balance does not. Repair Text Errors runs, and the cues that the cleaner's
 * text corrections change, such as a broken character, an escape code, or a malformed timing
 * line, count as text errors too. The fixer's clean runs with Advertisements off, which leaves
 * only the text corrections, as Fix Subtitles runs them before it wraps a line, so a cue whose
 * line is long only because of a malformed timing line is a text error and not a long line. The
 * caller passes the corrected cues as well, because it already ran the cleaner for its count of
 * ads, and a cue that both name counts once. No ad is removed or counted here, and the cleaner's
 * count of ads is {@see SubtitleContentCheck::Ads}.
 *
 * A cue the cleaner would remove still counts toward a check it fails, because the count says
 * what the subtitle holds now. The example of a finding is the first of its cues that the cleaner
 * keeps, because Ads found already shows a removed cue and Clean takes it away, and it is a
 * removed cue only when the cleaner keeps none of them.
 *
 * A further check is one more entry in {@see REASONS} with the options it needs in
 * {@see OPTIONS}, and a case of {@see SubtitleContentCheck}. The preview reads SRT alone, so
 * a subtitle in another format has no finding here.
 */
class SubtitleFixChecks
{
    /**
     * The options that repair what Text errors counts: Repair Text Errors, and Subtitle Cleaning
     * with Advertisements off, which leaves only its text corrections, in every language.
     */
    private const array TEXT_ERROR_OPTIONS = [
        'normalize_text'   => true,
        SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION => true,
        SubtitleCleaningOptions::ADVERTISEMENTS => false,
        SubFixerTaskOptionsMapper::CLEANING_LANGUAGES_OPTION => [],
    ];

    /** The options that wrap what Long lines counts, which keep the breaks of every line that fits. */
    private const array LONG_LINE_OPTIONS = [
        'break_long_lines' => true,
        'keep_line_breaks' => true,
    ];

    /** The options of Fix Subtitle Files the preview runs with, over every option turned off. */
    private const array OPTIONS = [
        ...self::LONG_LINE_OPTIONS,
        ...self::TEXT_ERROR_OPTIONS,
    ];

    /** The check each reason of the fixer counts toward, by {@see FixReason}'s value. */
    private const array REASONS = [
        FixReason::LongLinesWrapped->value => SubtitleContentCheck::LongLines,
        FixReason::TextNormalized->value   => SubtitleContentCheck::TextErrors,
        FixReason::Cleaned->value          => SubtitleContentCheck::TextErrors,
    ];

    public function __construct(private readonly FixPreview $preview) {}

    /**
     * What each check found in an SRT subtitle's text, in the order of {@see REASONS}. A
     * subtitle the fixer cannot read, and one in another format, has no finding.
     *
     * @param array<string, string> $corrected the text of each cue the cleaner's text corrections change, by {@see self::cueKey()}, in the subtitle's order
     * @param array<string, true> $removed the cues the cleaner would remove, by {@see self::cueKey()}
     * @param string|null $language the two- or three-letter code of the language the subtitle's file name claims, which the fixer repairs by where the text cannot say its own, or null for a name that claims none
     * @return list<SubtitleContentFinding>
     */
    public function findings(string $text, string $extension, array $corrected = [], array $removed = [], ?string $language = null): array
    {
        if (strtolower($extension) !== 'srt') {
            return [];
        }
        $off = array_fill_keys(array_keys(SubFixerTaskOptionsMapper::TASK_DEFAULTS), false);
        // The fixer reads the language a subtitle's name claims from its name, so the name here
        // carries the language given.
        $name = $language === null || preg_match('/^[A-Za-z]{2,3}$/', $language) !== 1 ? 'subtitle.srt' : 'subtitle.' . strtolower($language) . '.srt';
        $preview = $this->preview->fromText($text, $name, [...$off, ...self::OPTIONS]);
        if ($preview->isFailure()) {
            return [];
        }
        $data = $preview->getValue();
        /** @var CueList $before */
        $before = $data['before'];
        /** @var array<string, array<string, string>> $cues the text of each cue a check counts, by check and by cue */
        $cues = [];
        foreach ($data['groups'] as $number => $group) {
            if (!$group->changed) {
                continue;
            }
            $checks = [];
            foreach ($group->reasons as $reason) {
                $check = self::REASONS[$reason->value] ?? null;
                if ($check !== null) {
                    $checks[$check->value] = true;
                }
            }
            foreach (array_keys($checks) as $check) {
                if ($group->before === []) {
                    $cues[$check]['group ' . $number] ??= '';
                }
                foreach ($group->before as $index) {
                    $cue = $before->cues[$index] ?? null;
                    if ($cue !== null) {
                        $cues[$check][self::cueKey($cue->startMs, $cue->endMs)] ??= $cue->text;
                    }
                }
            }
        }
        $textErrors = SubtitleContentCheck::TextErrors->value;
        $cues[$textErrors] = ($cues[$textErrors] ?? []) + $corrected;

        $findings = [];
        foreach (self::REASONS as $check) {
            $found = $cues[$check->value] ?? [];
            if ($found !== [] && !isset($findings[$check->value])) {
                $kept = array_diff_key($found, $removed);
                $findings[$check->value] = SubtitleContentFinding::of($check, count($found), (string) array_first($kept === [] ? $found : $kept));
            }
        }

        return array_values($findings);
    }

    /**
     * The options Fix opens with from the alert of a check, which repair only what the check
     * counts, or none when Fix opens with its preset as it does from anywhere else. Each check
     * opens Fix with every option of Fix Subtitle Files off except those that repair what it
     * counts: Text errors with those that repair a text error, and Long lines with Wrap Long
     * Lines and the option that keeps the line breaks of the lines that fit, so Fix changes
     * nothing else.
     *
     * @return array<string, mixed>
     */
    public static function fixOptionsFor(?SubtitleContentCheck $check): array
    {
        $repairs = match ($check) {
            SubtitleContentCheck::TextErrors => self::TEXT_ERROR_OPTIONS,
            SubtitleContentCheck::LongLines => self::LONG_LINE_OPTIONS,
            default => null,
        };

        return $repairs === null ? [] : [...array_fill_keys(array_keys(SubFixerTaskOptionsMapper::TASK_DEFAULTS), false), ...$repairs];
    }

    /** The key that names one cue by its times, so that a cue of the fixer's and the same cue of the cleaner's match. */
    public static function cueKey(int $startMs, int $endMs): string
    {
        return $startMs . '|' . $endMs;
    }
}
