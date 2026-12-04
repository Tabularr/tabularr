<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;

/**
 * Leaves no two cues on screen at once, for a track in a container that shows one cue at a
 * time, such as an MP4 text track.
 *
 * It runs last, so it also catches the overlaps the other steps make, such as a sound
 * description moved to the top beside its dialogue. A cue that overlaps the next one ends
 * before it when it keeps the minimum duration. Otherwise the two become one cue spanning
 * both, with the top-positioned text first, because a merged cue shows at the bottom.
 */
class RemoveOverlaps implements PluginInterface
{
    private const string TOP = '{\an8}';

    private SrtFile $srtFile;

    public function __construct(
        private readonly SubFixerOptions      $config,
        private readonly ConsoleReportPrinter $printer,
        FixReportCollector   $reports,
        SubFixerTextTools    $utils,
        SrtLineFactory       $srtLineFactory,
    ) {}

    #[\Override]
    public function newFileInit(SrtFile $srtFile, SubFixerStats $stats): void
    {
        $this->srtFile = $srtFile;
    }

    /** @param array<string, mixed> $options */
    #[\Override]
    public function run(array $options = []): void
    {
        /** @var list<SrtLine> $lines */
        $lines = array_values($this->srtFile->getLines());
        usort($lines, static fn(SrtLine $a, SrtLine $b): int => $a->getStart() <=> $b->getStart());

        $key = 0;
        while ($key < count($lines) - 1) {
            $line = $lines[$key];
            $next = $lines[$key + 1];
            if ($line->getEnd() <= $next->getStart()) {
                $key++;
                continue;
            }

            $shortenedEnd = $next->getStart() - $this->config->GAP_BETWEEN_LINES;
            if ($shortenedEnd - $line->getStart() >= $this->config->MINIMUM_DURATION) {
                $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'Overlap removal', false, '', '', 'Shortened'));
                $line->setEnd($shortenedEnd);
                $key++;
                continue;
            }

            // The merged cue may now reach the one after, so the same key is checked again.
            $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'Overlap removal', false, '', '', 'Merged'));
            $end = max($line->getEnd(), $next->getEnd());
            $line->absorb($next);
            $line->setText(self::mergedText($line, $next));
            $line->setEnd($end);
            $line->setMerged(true);
            array_splice($lines, $key + 1, 1);
        }

        $this->srtFile->setLines($lines);
    }

    /** The two texts on one cue: the top-positioned one first, and a top tag only when both had one. */
    private static function mergedText(SrtLine $line, SrtLine $next): string
    {
        $first = $line;
        $second = $next;
        if ($next->isAn8() && !$line->isAn8()) {
            [$first, $second] = [$next, $line];
        }
        $both = $line->isAn8() && $next->isAn8();
        $text = self::withoutTop($first->getText()) . "\n" . self::withoutTop($second->getText());

        return $both ? self::TOP . $text : $text;
    }

    private static function withoutTop(string $text): string
    {
        return trim(str_replace(self::TOP, '', $text));
    }
}
