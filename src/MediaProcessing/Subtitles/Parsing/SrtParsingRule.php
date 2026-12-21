<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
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
        $this->logger->debug('parseFile: ' . LogText::name($subtitleFile->getBaseName()) . ' (' . CountFormatter::withNoun(strlen($subtitleFile->getContents()), 'byte', 'bytes') . ')', LogCategory::forClass(self::class));

        // Every arrow counts, and every tilde with a digit after it, which is where a timing line
        // joined by a tilde can be, so the count stays above the cues the pattern finds.
        $joins = substr_count($subtitleFile->getContents(), '-->') + preg_match_all('/~\h*+\d/', $subtitleFile->getContents());
        if ($joins > SettingsRegistry::SUBTITLE_MAX_CUES) {
            return Result::parsingFailure('Too many cues in ' . LogText::name($subtitleFile->getBaseName()) . '.');
        }

        $lines = [];
        $originalLines = [];
        $index = 0;
        $header = '';
        $contents = $subtitleFile->getContents();
        $read = 0;
        // One cue at a time, because every match of a long subtitle together takes far more memory
        // than its lines do.
        while (($matched = preg_match(self::CUE, $contents, $found, PREG_OFFSET_CAPTURE, $read)) === 1) {
            // The header is the text before the first cue.
            if ($index === 0 && $found[0][1] > 0) {
                $header = substr($contents, 0, $found[0][1]);
            }
            $read = $found[0][1] + strlen($found[0][0]);
            $parsedLine = array_map(static fn(array $group): string => $group[0], $found);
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

        // PCRE gives up on a pathological subject by returning false. A 10 MB cue with no
        // terminator blows the backtrack limit that way. Read as "no more cues" that is a success
        // carrying the cues before it alone, and the writing side installs it over the original. A
        // regex engine that quit is a parse failure, and says so.
        if ($matched === false) {
            return Result::parsingFailure(sprintf(
                'Could not scan %s for cues: %s.',
                LogText::name($subtitleFile->getBaseName()),
                preg_last_error_msg(),
            ));
        }

        if ($header !== '') {
            $subtitleFile->setHeader($header);
        }
        $subtitleFile->setLines($lines);
        $subtitleFile->setOriginalLines($originalLines);
        $subtitleFile->setContents('');
        $this->logger->debug('parseFile: parsed ' . CountFormatter::withNoun(count($lines), 'line', 'lines'), LogCategory::forClass(self::class));
        return Result::success();
    }
}
