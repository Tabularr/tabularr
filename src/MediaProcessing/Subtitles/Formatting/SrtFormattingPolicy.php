<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Formatting;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;

class SrtFormattingPolicy implements SubtitleFormattingPolicy
{
    /** The box a SubRip cue may give after its end time, `X1:100 X2:500 Y1:10 Y2:40`. */
    private const string COORDINATES = '/\AX1:\h*-?\d+\h+X2:\h*-?\d+\h+Y1:\h*-?\d+\h+Y2:\h*-?\d+\z/i';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly StringUtils     $stringUtils,
    ) {}

    /**
     * @param SubtitleFile $subtitleFile
     * @return Result<null>
     */
    #[\Override]
    public function formatToTarget(SubtitleFile $subtitleFile): Result
    {
        if (empty($subtitleFile->getLines())) {
            return Result::parsingFailure("No dialogues found to format.");
        }

        $this->logger->debug('formatToTarget: ' . count($subtitleFile->getLines()) . ' lines in ' . LogText::name($subtitleFile->getBaseName()), LogCategory::forClass(self::class));
        $lines = $subtitleFile->getLines();

        // A copy carrying indices, to track the original order.
        $indexedLines = array_map(function ($line, $index) {
            return ['line' => $line, 'index' => $index];
        }, $lines, array_keys($lines));

        // Sort the lines by start time.
        usort($indexedLines, function ($a, $b) {
            return $a['line']->getStartTime() <=> $b['line']->getStartTime();
        });

        // Check whether the order changed.
        $orderChanged = false;
        foreach ($indexedLines as $newIndex => $item) {
            if ($item['index'] !== $newIndex) {
                $orderChanged = true;
                break;
            }
        }

        // A changed order sets the modified flag, whose reason tells a run about it, so the line
        // is for debugging, because a page that reads a subtitle's facts sorts its cues too.
        if ($orderChanged) {
            $this->logger->debug(
                'The cues of ' . LogText::name($subtitleFile->getBaseName()) . ' are out of order, so they are sorted by their start times.',
                LogCategory::forClass(self::class),
            );
            $subtitleFile->markModified(SubtitleChangeReason::CuesReordered);
        }

        // Extract the sorted lines.
        $lines = array_column($indexedLines, 'line');

        $output = [];
        $index = 0;
        foreach ($lines as $subtitleLine) {
            $start = $this->normalizeTime((float) $subtitleLine->getStartTime());
            $end = $this->normalizeTime((float) $subtitleLine->getEndTime());
            $text = $this->stringUtils->trimEachLine($subtitleLine->getText());

            $index++;
            $output[] = $index;
            // SubRip's own box coordinates stay on the timing line. WebVTT cue settings do not.
            $coordinates = preg_match(self::COORDINATES, $subtitleLine->getStyle()) === 1 ? ' ' . $subtitleLine->getStyle() : '';
            $output[] = $start . ' --> ' . $end . $coordinates;
            $output[] = $text;
            $output[] = '';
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
        // Case-insensitive, because every other extension decision in this subsystem is.
        // `SubtitleFile::getExtension()` lowercases, `SubtitleTrimmer` and
        // `SubtitleFormatter` dispatch on that lowered value, and `SidecarSubtitleScanner`
        // matches sidecars case-insensitively. A case-sensitive check here lets a `.ASS`
        // input fall through unchanged, and `SubtitleConversionPipeline` then writes the
        // converted SRT text back over the ASS file: the original destroyed, no `.srt`
        // produced, and a file whose contents no longer match its name. The replacement is
        // lowercase, which is the extension this app writes rather than the one it was
        // handed.
        // A file that waits for its place keeps its waiting ending after the new extension.
        $named = TempDirectoryNames::withoutWaitingEnding($inputFile);
        $name = (preg_replace('/\.(webvtt|vtt|ass)$/i', '.srt', $named) ?? $named) . substr($inputFile, strlen($named));
        return Result::successWithString($name, 'Output filename resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** A time as SubRip writes it, rounded to the millisecond as a whole so a fraction never reaches 1000, and never below zero. */
    private function normalizeTime(float $seconds): string
    {
        $units = max(0, (int) round($seconds * 1000));

        return sprintf('%02d:%02d:%02d,%03d', intdiv($units, 3_600_000), intdiv($units, 60_000) % 60, intdiv($units, 1000) % 60, $units % 1000);
    }
}
