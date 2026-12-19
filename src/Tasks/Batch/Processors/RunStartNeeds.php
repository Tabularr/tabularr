<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Tasks\Batch\Contracts\ChecksFileNeedsInterface;
use App\Tasks\Batch\Models\MissingNeed;
use App\Tasks\Contracts\ToolFiles;

/**
 * Whether every file of a run needs a tool or a model that cannot run here, asked before the run's
 * first file, so a run that could do nothing stops at its start with one sentence that names what
 * is missing and where to install it, rather than opening each file to skip it.
 *
 * The engine judges the tools the task declares in `toolsFor` for an MKV, for any other file, and
 * for an MP4, M4V, or MOV, by each file's extension, and a processor that implements
 * {@see ChecksFileNeedsInterface} judges the rest from what the library stores of each file. A file
 * either of them cannot judge can be worked on, so the run goes on. The files are asked a page at a
 * time, and the first file that can be worked on ends the check, so a run with nothing missing asks
 * nothing and a run with one file to work on asks no further.
 */
final readonly class RunStartNeeds
{
    /**
     * @param array<string, list<MissingNeed>> $toolsByFiles The missing tools of each `toolsFor` key the extension tells.
     * @param list<MissingNeed> $processorNeeds What the processor says a file may need that is missing.
     */
    public function __construct(
        private array $toolsByFiles = [],
        private ?ChecksFileNeedsInterface $processor = null,
        private array $processorNeeds = [],
    ) {}

    /** A run that checks nothing, as a run with nothing missing. */
    public static function none(): self
    {
        return new self([], null, []);
    }

    /**
     * The check of a run whose task declares these missing tools by the files that need them, and
     * whose processor may tell more.
     *
     * @param array<string, list<MissingNeed>> $toolsByFiles
     */
    public static function of(array $toolsByFiles, object $processor): self
    {
        $judged = array_filter(
            $toolsByFiles,
            static fn(array $needs, string $files): bool => $needs !== [] && ToolFiles::holds($files, '') !== null,
            ARRAY_FILTER_USE_BOTH,
        );
        $checks = $processor instanceof ChecksFileNeedsInterface ? $processor : null;

        return new self($judged, $checks, $checks?->missingNeeds() ?? []);
    }

    /** Whether the run has anything to check, which is false while everything it may need is here. */
    public function checksFiles(): bool
    {
        return $this->toolsByFiles !== [] || $this->processorNeeds !== [];
    }

    /**
     * The sentence a run stops with when every one of its files needs something missing, or null
     * when one file can be worked on or the run has no file.
     *
     * @param iterable<list<string>> $pages The run's files, a page at a time.
     */
    public function stopSentence(iterable $pages): ?string
    {
        if (!$this->checksFiles()) {
            return null;
        }
        $needed = [];
        $files = 0;
        foreach ($pages as $paths) {
            if ($paths === []) {
                continue;
            }
            $waiting = $this->waiting($paths);
            foreach ($paths as $path) {
                if (!isset($waiting[$path])) {
                    return null;
                }
                $needed += $waiting[$path];
                $files++;
            }
        }

        $needed = array_values($needed);

        return $needed === [] ? null : self::sentence($needed, $files);
    }

    /**
     * Each of `$paths` that needs something missing, with what it needs, keyed by its key.
     *
     * @param list<string> $paths
     * @return array<string, array<string, MissingNeed>>
     */
    private function waiting(array $paths): array
    {
        $waiting = [];
        foreach ($paths as $path) {
            foreach ($this->toolsByFiles as $files => $needs) {
                if (ToolFiles::holds($files, $path) === true) {
                    foreach ($needs as $need) {
                        $waiting[$path][$need->key] = $need;
                    }
                }
            }
        }
        if ($this->processor !== null && $this->processorNeeds !== []) {
            $byKey = [];
            foreach ($this->processorNeeds as $need) {
                $byKey[$need->key] = $need;
            }
            foreach ($this->processor->filesWaitingFor($paths, $this->processorNeeds) as $path => $key) {
                if (isset($byKey[$key])) {
                    $waiting[$path][$key] = $byKey[$key];
                }
            }
        }

        return $waiting;
    }

    /**
     * What a run says when every one of its `$files` files needs what `$needed` names: the cause
     * first, so the line that is read names it, and then where to install each.
     *
     * @param non-empty-list<MissingNeed> $needed
     */
    private static function sentence(array $needed, int $files): string
    {
        $steps = implode(' ', array_values(array_unique(array_map(static fn(MissingNeed $need): string => $need->step, $needed))));
        $every = $files === 1 ? 'the file of this run needs' : 'every file of this run needs';
        if (\count($needed) === 1) {
            return $needed[0]->cause . ', and ' . $every . ' it, so the run stopped before its first file. ' . $steps;
        }
        $causes = implode(' ', array_map(static fn(MissingNeed $need): string => $need->cause . '.', $needed));

        return ucfirst($every) . ' a tool or a model that cannot run here, so the run stopped before its first file. '
            . $causes . ' ' . $steps;
    }
}
