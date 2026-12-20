<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\CueTime;
use App\MediaProcessing\Subtitles\SubtitleFile;

/**
 * Reads SRT, and WebVTT through {@see VttParsingRule}, into lines holding the file's own text.
 *
 * Each row of a cue is trimmed and blank rows are dropped. Any repair of the text is a
 * choice made later, by {@see \App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector}.
 */
class SrtParsingRule implements SubtitleParsingRule
{
    /**
     * One cue and the whitespace after it. An index begins where a run of digits does. Tried at each
     * digit of the run, a run of a million holds the scan for minutes, and no PCRE limit counts it.
     */
    public const string CUE = '/(?:(?<!\d)(?P<Index>\d++)\h*+(?:\r\n?|\n))?'
        . CueTime::NAMED_TIMES
        . '(?P<Style>' . CueTime::REST_OF_LINE . ')(?:\r\n?|\n)(?P<Text>' . CueTime::TEXT . '/s';

    /** Longest run of digits still read as a cue's own index; beyond it, `(int)` saturates. */
    private const int MAX_INDEX_DIGITS = 9;

    /**
     * @param LoggerInterface $logger
     * @param SubtitleLineFactory $subtitleLineFactory
     * @param StringUtils $stringUtils
     */
    public function __construct(
        private readonly LoggerInterface     $logger,
        private readonly SubtitleLineFactory $subtitleLineFactory,
        private readonly StringUtils         $stringUtils,
    ) {}

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<null>
     */
    #[\Override]
    public function parseFile(SubtitleFile $subtitleFile): Result
    {
        $this->logger->debug('parseFile: ' . LogText::name($subtitleFile->getBaseName()) . ' (' . strlen($subtitleFile->getContents()) . ' byte(s))', LogCategory::forClass(self::class));

        // Every arrow counts, and every tilde with a digit after it, which is where a timing line
        // joined by a tilde can be, so the count stays above the cues the pattern finds.
        $joins = substr_count($subtitleFile->getContents(), '-->') + preg_match_all('/~\h*+\d/', $subtitleFile->getContents());
        if ($joins > SettingsRegistry::SUBTITLE_MAX_CUES) {
            return Result::parsingFailure('Too many cues in ' . LogText::name($subtitleFile->getBaseName()) . '.');
        }

        $matched = preg_match_all(self::CUE, $subtitleFile->getContents(), $parsedLines, PREG_SET_ORDER);

        // PCRE gives up on a pathological subject by returning false and leaving
        // $parsedLines empty. A 10 MB cue with no terminator blows the backtrack limit that
        // way. Read as "no cues" that is a success carrying zero lines, which cannot be
        // told from a subtitle that has none, and the writing side installs it over the
        // original. A regex engine that quit is a parse failure, and says so.
        if ($matched === false) {
            return Result::parsingFailure(sprintf(
                'Could not scan %s for cues: %s.',
                LogText::name($subtitleFile->getBaseName()),
                preg_last_error_msg(),
            ));
        }

        $lines = [];
        $originalLines = [];
        $index = 0;

        foreach ($parsedLines as $parsedLine) {
            // The index only displays a reference to the original. The writing strategy
            // ignores it.

            $line = $this->subtitleLineFactory->create();

            $index++;
            // The file's own cue number, but only when it is one. `\d+` matches a
            // thirty-digit run as readily as "7", and `(int)` on that saturates to
            // PHP_INT_MAX, a fabricated index that points at nothing in the original.
            // Anything that is not a plausible ordinal falls back to this parser's own
            // running count, which is what the field is for.
            //
            // `ctype_digit()` is redundant today and no test can distinguish it. The `Index`
            // group captures `\d+` alone, so this is either all digits or '', and '' fails
            // the `!== 0` clause anyway. It stops being redundant the moment that group is
            // widened.
            $declaredIndex = trim($parsedLine['Index']);
            $line->setIndex(
                ctype_digit($declaredIndex)
                && strlen(ltrim($declaredIndex, '0')) <= self::MAX_INDEX_DIGITS
                && (int) $declaredIndex !== 0
                    ? (int) $declaredIndex
                    : $index,
            );

            $line->setOriginalIndex($line->getIndex());
            $line->setStartTime($this->stringUtils->convertSubtitleTimeToSeconds($parsedLine['Start']));
            $line->setEndTime($this->stringUtils->convertSubtitleTimeToSeconds($parsedLine['End']));
            $line->setOriginalStartTime(trim($parsedLine['Start']));
            $line->setOriginalEndTime(trim($parsedLine['End']));
            $line->setText($this->stringUtils->trimEachLine($parsedLine['Text']));
            $line->setStyle(trim($parsedLine['Style']));
            $lines[] = $line;
            $originalLines[] = clone $line;
        }

        // The header is the text before the first cue, which is where the first match of the cue
        // pattern starts. Finding it by that offset reads the text once, at any length, where a
        // pattern that stretches over the text met PCRE's backtrack limit at about a megabyte.
        if ($parsedLines !== [] && preg_match(self::CUE, $subtitleFile->getContents(), $first, PREG_OFFSET_CAPTURE) === 1 && $first[0][1] > 0) {
            $subtitleFile->setHeader(substr($subtitleFile->getContents(), 0, $first[0][1]));
        }

        $subtitleFile->setLines($lines);
        $subtitleFile->setOriginalLines($originalLines);
        $subtitleFile->setContents('');
        $this->logger->debug('parseFile: parsed ' . count($lines) . ' line(s)', LogCategory::forClass(self::class));
        return Result::success();
    }
}
