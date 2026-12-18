<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that takes other files than the run found, as Write NFO Files takes a series' file
 * before its episodes and an album's file in place of its tracks, and Remove .plexmatch Files adds
 * the files of folders no video is left in.
 *
 * A run asks it in three steps, so the processor can be asked a buffer of found files at a time
 * and holds no list of the whole run: {@see beginNarrowing()} once, before the first buffer, where
 * the processor sets up its run and asks another app what it asks once a run;
 * {@see narrowBuffer()} for each buffer of found files, in the run's order; and
 * {@see filesAfterNarrowing()} once after the last, for the files the run takes after every file
 * it found. The run counts what the processor takes. {@see narrowFoundFiles()} asks all three for
 * a run that holds its whole list, and {@see \App\Tasks\Batch\Processors\NarrowsInBuffers} writes
 * it so. Asked in buffers or at once, a processor takes the same files in the same order.
 *
 * A task that works once for each season or title declares its report unit on `#[Task]` instead
 * of taking one file for each, so the runner gives the unit one row and its files their own
 * reports.
 */
interface NarrowsFoundFilesInterface
{
    /**
     * The three steps over the whole run at once.
     *
     * @param list<string> $files Every file the run found, in its order.
     * @return list<string> The ones it processes, in the same order, then the files after them.
     */
    public function narrowFoundFiles(array $files): array;

    /** Starts the run's narrowing, before the first buffer: the state of a run, and what it asks once. */
    public function beginNarrowing(): void;

    /**
     * @param list<string> $files A buffer of the files the run found, in its order.
     * @return list<string> The ones it processes, in the same order.
     */
    public function narrowBuffer(array $files): array;

    /**
     * The paths the run takes after every file it found, once the last buffer was narrowed.
     *
     * @return list<string>
     */
    public function filesAfterNarrowing(): array;
}
