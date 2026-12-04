<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The synchronous `exec()` boundary, as an injectable seam.
 *
 * {@see \App\Library\FileUse\MediaCompletenessInspector} runs its decode pipeline through it,
 * because that pipeline is a shell command line. Every other caller uses
 * {@see \App\Core\Process\CommandRunner}, which takes an argv list.
 *
 * Being an interface rather than a bare `exec()` call is what makes those callers testable.
 * Without it a success branch is unreachable in a unit test, the suite can assert only the
 * failure mapping, and it asserts that by relying on the binary being absent, which inverts
 * on a machine that has it installed.
 */
interface CommandExecutor
{
    /**
     * Runs a shell command to completion.
     *
     * @return array{output: string, exitCode: int, seconds: float} The stdout lines joined
     *         with "\n", the process exit code, and how long the run took, which is what tells
     *         a deadline's kill from another hand's in {@see PosixTimeout::timedOut()}.
     */
    public function execute(string $command): array;
}
