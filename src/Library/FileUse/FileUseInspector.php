<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * The single authority behind the `check_file_use` task option, answering whether a file
 * must wait for a writer or queued work.
 *
 * Its scope is any connected program using the file, a person watching it included. A
 * concurrent writer is the case that corrupts. A reader is not safe by construction, because
 * a track edit runs mkvpropedit on the file in place and then renames it, so a media server
 * stream sees its header change and its path go. See docs/FILE_USE.md "The inspector".
 *
 * Probes are consulted in the order the composition root registers them, cheapest first, and
 * the first `InUse` wins, so a file already ruled busy by a free local stat never pays for an
 * HTTP probe. `Unknown` is collected and never outranks a definite answer: it is the verdict
 * only when nothing found a writer and at least one probe could not see its source.
 *
 * The caller decides what an `Unknown` means. See
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::checkItem()}.
 */
final class FileUseInspector
{
    /** @param list<FileUseProbe> $probes Cost-ordered; the composition root owns the order. */
    public function __construct(private readonly array $probes) {}

    /**
     * @param string $path Absolute path of a file the caller has already confirmed exists.
     */
    public function inspect(string $path): FileUseVerdict
    {
        if ($path === '') {
            return FileUseVerdict::unknown('inspector', 'no path to inspect');
        }

        $unknown = null;

        foreach ($this->probes as $probe) {
            $verdict = $probe->probe($path);

            if ($verdict->isInUse()) {
                return $verdict;
            }

            // Remember the first unknown. Probes run cheapest first, so the earliest one to
            // lose sight of its source is the most informative thing to report when nothing
            // else finds a writer.
            if ($unknown === null && $verdict->isUnknown()) {
                $unknown = $verdict;
            }
        }

        return $unknown ?? FileUseVerdict::free('inspector');
    }
}
