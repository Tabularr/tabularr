<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Formatting;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\SubtitleFile;

class AssFormattingPolicy implements SubtitleFormattingPolicy
{
    public function __construct(private readonly StringUtils $stringUtils) {}

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<null>
     */
    #[\Override]
    public function formatToTarget(SubtitleFile $subtitleFile): Result
    {
        if (empty($subtitleFile->getLines())) {
            return Result::parsingFailure('No dialogues found in SRT content.');
        }

        if ($subtitleFile->getHeader()) {
            $output = [mb_trim($subtitleFile->getHeader())];
            $output [] = '';

            $output [] = '[Events]';
            $output [] = $subtitleFile->getEventHeader();

            $formatLine = $subtitleFile->getEventHeader();
            $formatFields = [];
            if (!empty($formatLine)) {
                // Remove 'Format: ' to reach the fields.
                $formatFields = array_map('trim', explode(',', substr($formatLine, 7)));
            }

            // Each note goes back before the event it stood before, or before the next one kept.
            $notes = $subtitleFile->getEventNotes();
            ksort($notes);
            foreach ($subtitleFile->getLines() as $line) {
                foreach ($notes as $before => $noteRows) {
                    if ($before > $line->getOriginalIndex()) {
                        break;
                    }
                    array_push($output, ...$noteRows);
                    unset($notes[$before]);
                }
                if (empty($formatFields)) {
                    $output[] = $line->getFullLine() . "\n";
                    continue;
                }

                // The full line, checked against the event-line format.
                $fullLine = $line->getFullLine();
                if (!preg_match('/^([A-Za-z]+:)\s*(.*)$/', $fullLine, $matches)) {
                    $output[] = $fullLine . "\n";
                    continue;
                }

                $lineKey = $matches[1]; // e.g., "Dialogue:", "Comment:"
                $lineData = $matches[2]; // The rest of the line after the key

                $textIndex = array_search('Text', $formatFields, true);
                if ($textIndex === false) {
                    $output[] = $fullLine . "\n";
                    continue;
                }
                $expectedFieldsBeforeText = $textIndex;

                // Split the line into parts.
                $parts = explode(',', $lineData);
                if (count($parts) < $expectedFieldsBeforeText + 1) {
                    // A malformed line is skipped rather than fatal.
                    $output[] = $fullLine . "\n";
                    continue;
                }

                // Extract the fields before Text.
                $preTextFields = array_slice($parts, 0, $expectedFieldsBeforeText);
                // The rest is the Text field, preserved as it stands so it still parses.
                $originalText = implode(',', array_slice($parts, $expectedFieldsBeforeText));

                // Map the fields to the format.
                $dialogueData = array_combine(
                    array_slice($formatFields, 0, $textIndex),
                    array_map('trim', $preTextFields),
                );

                // The processed text from $line->getText() keeps the two consistent.
                $text = $this->stringUtils->trimEachLine($this->processText($line->getText()));

                // Update the Start and End times.
                $dialogueData['Start'] = $this->normalizeTime((float) $line->getStartTime());
                $dialogueData['End'] = $this->normalizeTime((float) $line->getEndTime());
                $dialogueData['Text'] = $text;

                // Build the output line.
                $fieldValues = array_values($dialogueData);
                $text = array_pop($fieldValues); // Text is the last field
                $preText = implode(',', $fieldValues);

                $output[] = $lineKey . ' ' . $preText . ',' . $text;
            }

            foreach ($notes as $noteRows) {
                array_push($output, ...$noteRows);
            }

            // The footer goes after the [Events] section, a blank line apart.
            if (trim($subtitleFile->getFooter()) !== '') {
                $output[] = '';
            }
            $output [] = $subtitleFile->getFooter();

        } else {
            $output = [
                '[Script Info]',
                'Title: Converted from SRT',
                'ScriptType: v4.00+',
                'Collisions: Normal',
                'PlayDepth: 0',
                'ScaledBorderAndShadow: Yes',
                '',
                '[V4+ Styles]',
                'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
                'Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,1,2,10,10,10,1',
                '',
                '[Events]',
                'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
            ];
            foreach ($subtitleFile->getLines() as $line) {
                $start = $this->normalizeTime((float) $line->getStartTime());
                $end = $this->normalizeTime((float) $line->getEndTime());
                $text = $this->stringUtils->trimEachLine($this->processText($line->getText()));
                $output[] = 'Dialogue: 0,' . $start . ',' . $end . ',Default,,0,0,0,,' . $text;
            }
        }

        $subtitleFile->setContents(implode("\n", $output));
        return Result::success();
    }

    /**
     * @param string $inputFile
     * @return Result<string>
     */
    #[\Override]
    public function getOutputFileName(string $inputFile): Result
    {
        // Case-insensitive for the reason spelled out on
        // {@see SrtFormattingPolicy::getOutputFileName()}: a `.SRT` input that falls
        // through unchanged gets ASS text written over it under an SRT name.
        // A file that waits for its place keeps its waiting ending after the new extension.
        $named = TempDirectoryNames::withoutWaitingEnding($inputFile);
        $name = (preg_replace('/\.srt$/i', '.ass', $named) ?? $named) . substr($inputFile, strlen($named));
        return Result::successWithString($name, 'Output filename resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** A time as ASS writes it, rounded to the hundredth as a whole so a fraction never reaches 100, and never below zero. */
    private function normalizeTime(float $seconds): string
    {
        $units = max(0, (int) round($seconds * 100));

        return sprintf('%d:%02d:%02d.%02d', intdiv($units, 360_000), intdiv($units, 6000) % 60, intdiv($units, 100) % 60, $units % 100);
    }

    /**
     * @param string $text
     * @return string
     */
    private function processText(string $text): string
    {
        $text = str_replace("\n", '\N', $text);
        $text = preg_replace('/<i>(.*?)<\/i>/', '{\i1}\1{\i0}', $text) ?? $text;
        return mb_trim($text);
    }
}
