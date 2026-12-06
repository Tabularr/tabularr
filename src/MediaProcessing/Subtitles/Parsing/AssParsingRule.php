<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\SubtitleFile;

class AssParsingRule implements SubtitleParsingRule
{
    /** The most fields a `Format:` row names. The format itself has ten. */
    private const int MAX_FIELDS = 64;

    /** The most rows a file may have, the embedded fonts of a large one among them. */
    private const int MAX_ROWS = 1000000;

    /**
     * @param SubtitleLineFactory $subtitleLineFactory
     * @param StringUtils $stringUtils
     */
    public function __construct(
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
        if (substr_count($subtitleFile->getContents(), "\n") > self::MAX_ROWS) {
            return Result::parsingFailure('Too many rows in ' . LogText::name($subtitleFile->getBaseName()) . '.');
        }
        $fileLines = explode("\n", $subtitleFile->getContents());
        $inEvents = false;
        $afterEvents = false;
        $index = 0;
        $formatFields = [];

        // Built here, because each change to the file's own copy would copy it whole.
        $header = $subtitleFile->getHeader();
        $footer = $subtitleFile->getFooter();
        $lines = [];
        $originalLines = [];
        /** @var array<int, list<string>> $notes */
        $notes = [];
        foreach ($fileLines as $fileLine) {
            // Section headers.
            if (preg_match('/^\[(.+)\]$/', $fileLine, $matches)) {
                if ($matches[1] === 'Events') {
                    $inEvents = true;
                    $afterEvents = false;
                } elseif ($inEvents) {
                    // Another section after [Events] begins the footer.
                    $inEvents = false;
                    $afterEvents = true;
                }

                if (!$inEvents && !$afterEvents) {
                    // Before [Events] is the header.
                    $header .= $fileLine . "\n";
                } elseif ($afterEvents) {
                    // After [Events] is the footer.
                    $footer .= $fileLine . "\n";
                }
                continue;
            }

            if (!$inEvents && !$afterEvents) {
                // Still in the header.
                $header .= $fileLine . "\n";
                continue;
            }

            if ($afterEvents) {
                // In the footer.
                $footer .= $fileLine . "\n";
                continue;
            }

            // Inside the [Events] section.
            if (str_starts_with($fileLine, 'Format:')) {
                $subtitleFile->setEventHeader($fileLine);
                $formatParts = explode(',', substr($fileLine, 7), self::MAX_FIELDS);
                $formatFields = array_map('trim', $formatParts);
                continue;
            }

            // Any event line, such as Dialogue or Comment.
            if (preg_match('/^([A-Za-z]+:)\s*(.*)$/', $fileLine, $matches) && !empty($formatFields)) {
                $lineKey = $matches[1]; // e.g., "Dialogue:", "Comment:"
                $lineData = $matches[2]; // The rest of the line after the key
                $line = $this->subtitleLineFactory->create();
                $line->setFullLine($fileLine);

                // Manually split fields up to the Text field
                $textIndex = array_search('Text', $formatFields, true);
                if ($textIndex === false) {
                    return Result::parsingFailure('Format line missing required "Text" field.');
                }
                // Start and End are read by name out of $dialogueData below, and that map
                // holds only the fields before Text, so each has to be present and ahead of
                // it. A `Format:` line that omits either, or lists it after Text, reaches
                // that read as an undefined key and hands null to a `string` parameter,
                // which is an uncaught TypeError out of a subtitle file. All three required
                // fields are refused here with a typed failure instead.
                //
                // The `===` half of `>=` is unreachable, because array_search() returns the
                // first index of a distinct name, so Start can only share Text's index by
                // being "Text". It is written `>=` because the rule is that the field sits
                // before Text, and a `>` would be a different rule that happens to agree.
                foreach (['Start', 'End'] as $required) {
                    $requiredIndex = array_search($required, $formatFields, true);
                    if ($requiredIndex === false || $requiredIndex >= $textIndex) {
                        return Result::parsingFailure('Format line missing required "' . $required . '" field.');
                    }
                }
                $expectedFieldsBeforeText = $textIndex;

                // Split the line into parts.
                $parts = explode(',', $lineData, $expectedFieldsBeforeText + 1);
                if (count($parts) < $expectedFieldsBeforeText + 1) {
                    return Result::parsingFailure("Event line has fewer fields than expected: " . $fileLine);
                }

                // Extract the fields before Text.
                $preTextFields = array_slice($parts, 0, $expectedFieldsBeforeText);
                // The rest is the Text field, commas included.
                $text = implode(',', array_slice($parts, $expectedFieldsBeforeText));

                // Map the fields to the format.
                $dialogueData = array_combine(array_slice($formatFields, 0, $textIndex), array_map('trim', $preTextFields));
                $dialogueData['Text'] = $text; // Preserve quotes and commas

                if (++$index > SettingsRegistry::SUBTITLE_MAX_CUES) {
                    return Result::parsingFailure('Too many cues in ' . LogText::name($subtitleFile->getBaseName()) . '.');
                }
                $line->setIndex($index);
                $line->setOriginalIndex($index);
                $line->setStartTime($this->stringUtils->convertSubtitleTimeToSeconds($dialogueData['Start']));
                $line->setEndTime($this->stringUtils->convertSubtitleTimeToSeconds($dialogueData['End']));
                $line->setOriginalStartTime(trim($dialogueData['Start']));
                $line->setOriginalEndTime(trim($dialogueData['End']));
                $line->setText($this->stringUtils->trimEachLine($dialogueData['Text']));
                $line->setStyle($dialogueData['Style'] ?? '');
                $lines[] = $line;
                $originalLines[] = clone $line;
            } elseif (trim($fileLine) !== '') {
                // A note such as `; timed by`, kept before the event that follows it.
                $notes[$index + 1][] = $fileLine;
            }
        }

        // Trim the trailing newlines.
        $subtitleFile->setHeader(rtrim($header) . "\n");
        $subtitleFile->setFooter(rtrim($footer) . "\n");

        $subtitleFile->setLines($lines);
        $subtitleFile->setOriginalLines($originalLines);
        $subtitleFile->setEventNotes($notes);
        $subtitleFile->setContents('');
        return Result::success();
    }
}
