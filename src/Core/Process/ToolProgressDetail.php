<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Reports a running ffmpeg or mkvmerge to a viewer asking for detail.
 *
 * A long remux is otherwise silent until it ends, and the tool's own progress line is the
 * only sign it is moving. It watches the output {@see CommandRunner} hands it and writes the
 * latest progress line at most every {@see SettingsRegistry::TOOL_PROGRESS_DETAIL_INTERVAL_SECONDS} through
 * {@see LoggerInterface::detail()}, which reaches the live channel alone.
 */
final class ToolProgressDetail
{
    /** The output kept for finding the latest progress line. */
    private const int TAIL_BYTES = 4096;

    /** The longest progress line reported. */
    private const int MAX_LINE_CHARACTERS = 200;

    private string $tail = '';
    private float $reportedAt;

    /**
     * @param \Closure(string): void $report Writes one detail line.
     * @param \Closure(): float $clock Seconds, monotonic.
     */
    private function __construct(
        private readonly ExternalTool $tool,
        private readonly \Closure $report,
        private readonly \Closure $clock,
        private readonly float $startedAt,
        private readonly bool $readsStdout = true,
    ) {
        $this->reportedAt = $startedAt;
    }

    /**
     * A reporter for a command that runs ffmpeg or mkvmerge inside a job, or null for any
     * other command and outside a job.
     *
     * @param (\Closure(): float)|null $clock Seconds, monotonic, which a test supplies.
     */
    public static function forCommand(CommandLine $command, LoggerInterface $logger, ?\Closure $clock = null, ?int $jobId = null): ?self
    {
        $tool = $command->tool();
        if ($tool !== ExternalTool::Ffmpeg && $tool !== ExternalTool::MkvMerge) {
            return null;
        }
        if (($jobId ?? (int) getenv('TASK_JOB_ID')) <= 0) {
            return null;
        }
        $clock ??= static fn(): float => hrtime(true) / 1_000_000_000;

        $report = static function (string $line) use ($logger): void {
            $logger->detail($line, LogCategory::forClass(self::class));
        };

        return new self($tool, $report, $clock, $clock(), !ToolDataOutput::writesMedia($command));
    }

    /** Takes the output written since the last call, and reads stdout only where it holds text. */
    public function __invoke(string $stdout, string $stderr): void
    {
        $this->tail = substr($this->tail . ($this->readsStdout ? $stdout : '') . $stderr, -self::TAIL_BYTES);
        $now = ($this->clock)();
        if ($now - $this->reportedAt < SettingsRegistry::TOOL_PROGRESS_DETAIL_INTERVAL_SECONDS) {
            return;
        }
        $this->reportedAt = $now;

        $line = self::progressLine($this->tail);
        ($this->report)(
            $this->tool->value . ' has run for ' . (int) ($now - $this->startedAt) . ' s' . ($line === '' ? '.' : ': ' . $line),
        );
    }

    /**
     * The latest line that reads as progress: ffmpeg's `frame=… time=… speed=…` status or
     * mkvmerge's `Progress: 45%`. Both tools rewrite it in place with a carriage return.
     */
    public static function progressLine(string $output): string
    {
        $lines = preg_split('/[\r\n]+/', $output) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim((string) preg_replace('/\s+/', ' ', $lines[$i]));
            if (preg_match('/\b(?:time=|size=|frame=|Progress: )/', $line) === 1) {
                return mb_substr($line, 0, self::MAX_LINE_CHARACTERS);
            }
        }

        return '';
    }
}
