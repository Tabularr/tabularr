<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Repairs cue text as the enabled {@see CueTextCorrection}s say, after the parser has read it.
 *
 * The rules run in a fixed order whichever are enabled, so every correction on gives the
 * text the parser produced when it made these repairs itself. Each line is corrected once:
 * a converted subtitle that is then cleaned keeps the converter's pass. A malformed timing line
 * goes first, so the rules after it, and the wrapping and the long line check of Fix Subtitles,
 * read the cue's text without it.
 */
final readonly class CueTextCorrector
{
    /**
     * The fixed rules in the order they run. The stray cue number rule runs last and is
     * built per cue, because it matches numbers near the cue's own.
     *
     * @var list<array{string, string, CueTextCorrection}>
     */
    private const array RULES = [
        ['/(�™\?|â™\?|â™ª|â™)/miu', '♪', CueTextCorrection::BrokenCharacters],
        ['/(¶|<s m\/>)/miu', '♪', CueTextCorrection::MusicNotes],
        ['/\A#([^#]+)#\Z/m', '♪$1♪', CueTextCorrection::MusicNotes],
        ['/(â€™)/miu', '\'', CueTextCorrection::BrokenCharacters],
        // An ellipsis may also have lost the character between its first and last, as in â¦that's.
        ['/â(?:€|\x{80})?¦/u', '…', CueTextCorrection::BrokenCharacters],
        ['/(Γ©|Г©)/miu', 'é', CueTextCorrection::BrokenCharacters],
        // A hard space between two words stays a space, and one beside a space or a line end goes.
        ['/(?<=\S)(?:\\\\h)++(?=\S)/u', ' ', CueTextCorrection::EscapeCodes],
        ['/(?:\\\\h)++/u', '', CueTextCorrection::EscapeCodes],
        ['/(\\\")/miu', '"', CueTextCorrection::EscapeCodes],
    ];

    /**
     * A time as a timing line writes it, with its hours, minutes, seconds, and milliseconds, which
     * dialogue rarely writes, so a cue that mentions a time of day keeps it, and a whole time that
     * stands alone is kept as well, through {@see SPOKEN_TIME}.
     */
    private const string TIME = '\d{1,2}:\d{2}:\d{2}[,.]\d{3}';

    /** A time a malformed block cut short, such as `00:15:` or `00:15:14`. */
    private const string BROKEN_TIME = '\d{1,2}:(?:\d{2}(?::(?:\d{2}(?:[,.]\d{0,3})?)?)?)?';

    /**
     * What joins the two times of a timing line: the arrow, or the tilde some subtitle sites write
     * in its place, such as `00:03:30.800 ~ 00:03:32.580`.
     */
    private const string SEPARATOR = '(?:-+>|~)';

    /**
     * A malformed timing line inside a cue's text: the number of the cue whose block it came from,
     * when it is there, then at least one whole {@see TIME}, with the broken times and the
     * separators around it, and the spaces on either side. The cue number may stand on a row of its
     * own above the times, as it does in a block whose blank line was lost. A time inside angle
     * brackets is kept, because WebVTT writes the time of a karaoke word as a tag such as
     * `<00:00:05.500>`.
     */
    private const string TIMING_LINE = '/\h*(?:(?<![\d:,.<])\d{1,6}\h*\R?\h*)?(?:' . self::SEPARATOR . '\h*)?(?<![\d:,.<])(?:' . self::BROKEN_TIME . '\h*(?:' . self::SEPARATOR . '\h*)?)*'
        . self::TIME . '(?:\h*' . self::SEPARATOR . '(?:\h*(?:' . self::TIME . '|' . self::BROKEN_TIME . '))?)?(?![\d:,.>])\h*/u';

    /**
     * A whole time with nothing of a timing line beside it, no cue number, broken time, or
     * separator, which a person can say, such as "At 00:00:10,000 we leave.", so it is kept.
     */
    private const string SPOKEN_TIME = '/^\h*' . self::TIME . '\h*$/u';

    /** How far from the cue's own number a trailing number may be and still count as stray. */
    private const int STRAY_NUMBER_VARIANCE = 2;

    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * Corrects every line not corrected before, and records what changed on each line's
     * cleaner data. A changed line marks the file with `CueTextCorrected`.
     *
     * An ASS file is recorded as corrected with nothing applied, because `\h` is its hard
     * space and the corrections repair SRT text.
     *
     * @param list<CueTextCorrection> $corrections
     */
    public function correctFile(SubtitleFile $file, array $corrections): void
    {
        $corrections = in_array($file->getExtension(), ['ass', 'ssa'], true) ? [] : $corrections;
        $numbersAreStray = StrayCueNumbers::inMostCues(
            array_map(static fn($line): array => [$line->getIndex(), $line->getText()], $file->getLines()),
            self::STRAY_NUMBER_VARIANCE,
        );
        $changed = 0;
        foreach ($file->getLines() as $line) {
            $data = $line->getCleanerData();
            if ($data->isCorrected()) {
                continue;
            }

            $before = $line->getText();
            $corrected = $this->correctText($before, $line->getIndex(), $corrections, $numbersAreStray);
            $data->recordCorrections($before, $corrected['applied']);
            if ($corrected['applied'] === []) {
                continue;
            }

            $line->setText($corrected['text']);
            $changed++;
        }

        if ($changed > 0) {
            $file->markModified(SubtitleChangeReason::CueTextCorrected);
            $this->logger->debug('correctFile: corrected ' . CountFormatter::withNoun($changed, 'cue', 'cues') . ' in ' . LogText::name($file->getBaseName()), LogCategory::forClass(self::class));
        }
    }

    /**
     * The text with the enabled corrections applied, and the corrections that changed it.
     *
     * A failed replacement keeps the text, because PCRE refuses a `/u` pattern on text that
     * is not valid UTF-8, and an empty result would delete the cue's dialogue.
     *
     * @param list<CueTextCorrection> $corrections
     * @param bool $numbersAreStray Whether the subtitle carries its cue numbers below the text of most cues, as {@see StrayCueNumbers} tells, so a cue's own number is taken away.
     * @return array{text: string, applied: list<CueTextCorrection>}
     */
    public function correctText(string $text, int $cueNumber, array $corrections, bool $numbersAreStray = true): array
    {
        if ($text === '' || $corrections === []) {
            return ['text' => $text, 'applied' => []];
        }

        $rules = self::RULES;
        if ($numbersAreStray) {
            $rules[] = ['/\n' . self::numbersNear($cueNumber) . '\Z/m', '', CueTextCorrection::StrayCueNumbers];
        }

        $applied = [];
        if (in_array(CueTextCorrection::MalformedTimingLines, $corrections, true)) {
            $stripped = self::withoutTimingLines($text);
            if ($stripped !== $text) {
                $text = $stripped;
                $applied[] = CueTextCorrection::MalformedTimingLines;
            }
        }
        foreach ($rules as [$pattern, $replacement, $correction]) {
            if (!in_array($correction, $corrections, true)) {
                continue;
            }
            $replaced = preg_replace($pattern, $replacement, $text) ?? $text;
            if ($replaced === $text) {
                continue;
            }
            $text = $replaced;
            if (!in_array($correction, $applied, true)) {
                $applied[] = $correction;
            }
        }

        return ['text' => $text, 'applied' => $applied];
    }

    /**
     * The text without its malformed timing lines. A timing line inside a line becomes one space,
     * and a line it leaves empty goes, so the text on each side of it stays as it was. Each line
     * of a text that held one is trimmed, and a text that held none is returned as it is. A whole
     * time that stands alone in a sentence is no timing line, which {@see SPOKEN_TIME} says.
     */
    private static function withoutTimingLines(string $text): string
    {
        $replaced = preg_replace_callback(
            self::TIMING_LINE,
            static fn(array $match): string => preg_match(self::SPOKEN_TIME, $match[0]) === 1 ? $match[0] : ' ',
            $text,
        );
        if ($replaced === null || $replaced === $text) {
            return $text;
        }
        $lines = array_filter(array_map(trim(...), explode("\n", $replaced)), static fn(string $line): bool => $line !== '');

        return implode("\n", $lines);
    }

    /** An alternation of the whole numbers within the variance of `$number`, never below 0. */
    private static function numbersNear(int $number): string
    {
        $numbers = range(max(0, $number - self::STRAY_NUMBER_VARIANCE), $number + self::STRAY_NUMBER_VARIANCE);

        return '\b(' . implode('|', $numbers) . ')\b';
    }
}
