<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\PluginInterface;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;

/**
 * Repairs the plain timing mistakes of a subtitle, the step Repair Timing Mistakes runs.
 *
 * Three mistakes are repaired, and nothing else moves:
 *
 * - Cues out of order are put in the order of their starts. A cue that starts at the same
 *   time as another keeps its place after it.
 * - A cue whose end is not after its start, which a player never shows, ends after the time
 *   its text needs, or at the next cue's start when that comes sooner.
 * - A cue that runs into the next cue at the same place on the screen ends where the next
 *   one starts.
 *
 * An overlap that is meant stays as it is. A cue at the top of the screen beside one at the
 * bottom shows both, a cue that the one before holds entirely, such as a sign during a line of
 * dialogue, shows both, and a cue that would keep less than half its time shows two speakers
 * at once on purpose.
 */
class RepairTiming implements PluginInterface
{
    private SrtFile $srtFile;

    public function __construct(
        SubFixerOptions      $config,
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
        $lines = array_values($this->srtFile->getLines());
        $lines = $this->putInOrder($lines);
        $this->srtFile->setLines($lines);
        foreach ($lines as $key => $line) {
            $line->setKey($key);
        }

        foreach ($lines as $key => $line) {
            $next = $lines[$key + 1] ?? null;
            if ($line->getEnd() <= $line->getStart()) {
                $this->repairEnd($line, $next);
                continue;
            }
            if ($next !== null) {
                $this->repairOverlap($line, $next);
            }
        }
    }

    /**
     * The cues in the order of their starts, with each moved cue recording the repair.
     *
     * @param list<SrtLine> $lines
     * @return list<SrtLine>
     */
    private function putInOrder(array $lines): array
    {
        $ordered = $lines;
        // usort is stable, so cues that start together keep their order.
        usort($ordered, static fn(SrtLine $a, SrtLine $b): int => $a->getStart() <=> $b->getStart());
        foreach ($ordered as $position => $line) {
            if ($lines[$position] !== $line) {
                $line->addFixReason(FixReason::TimingRepaired, FixStep::STRUCTURE);
                $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'Out of order', true));
            }
        }

        return $ordered;
    }

    private function repairEnd(SrtLine $line, ?SrtLine $next): void
    {
        $end = $line->getStart() + $line->getIdealDuration();
        if ($next !== null && $next->getStart() > $line->getStart()) {
            $end = min($end, $next->getStart());
        }
        $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'End not after start', true));
        $line->setEnd($end);
    }

    private function repairOverlap(SrtLine $line, SrtLine $next): void
    {
        if ($next->getStart() >= $line->getEnd() || $next->getStart() < $line->getStart()) {
            return;
        }
        if ($line->isAn8() !== $next->isAn8() || $next->getEnd() <= $line->getEnd()) {
            return;
        }
        $kept = $next->getStart() - $line->getStart();
        if ($kept * 2 < $line->getDuration()) {
            return;
        }
        $this->printer->write($this->printer->warningHeader($line, 'brown', 'black', 'Overlap', false, '', '', 'Overlap: ' . ($line->getEnd() - $next->getStart())));
        $line->setEnd($next->getStart());
    }
}
