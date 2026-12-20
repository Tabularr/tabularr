<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\FileUse\FileUseVerdict;

/**
 * What keeps files from trading names: the file that cannot be renamed, why in words a person reads, and
 * the verdict of the file use check when another program has the file open, because the files then all
 * wait for a later run.
 */
final readonly class RingStop
{
    /** @param Result<ProcessOutcome>|null $own What the file that cannot be renamed reports itself, where the task has an answer of its own for it. */
    public function __construct(
        public string $path,
        public string $why,
        public ?FileUseVerdict $inUse = null,
        public ?Result $own = null,
    ) {}

    /**
     * The stop the file at `$path` causes with the result the task has for it.
     *
     * @param Result<mixed> $own
     */
    public static function by(string $path, Result $own): self
    {
        $outcome = $own->isSuccess() ? $own->getValue() : null;
        $report = $outcome instanceof ProcessOutcome ? $outcome->report : null;
        $why = $report === null ? ReaderMessage::of($own) : implode('. ', array_map(
            static fn(string $text): string => rtrim($text, '.'),
            array_filter([$report->summary, ...array_map(static fn(FileReportDetail $detail): string => $detail->text, $report->details)], static fn(string $text): bool => $text !== ''),
        ));

        /** @var Result<ProcessOutcome> $own A failure, or the skip the task answered with. */
        return new self($path, $why, own: $own);
    }
}
