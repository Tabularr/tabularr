<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;

/**
 * The spawner that actually starts the program, and the only one that does.
 *
 * Neither existing runner fits. {@see \App\Core\Process\CommandRunner} runs to completion,
 * and every verb here can block for as long as the user leaves a dialog open: "Open with"
 * is modal, and a path on a dead network mount costs the SMB timeout before anything is
 * drawn. A web request cannot wait for either. {@see DetachedProcess} is the right shape
 * and takes a fully quoted command string, and a string is what {@see CommandLine} exists
 * to avoid, because `escapeshellarg()` deletes `%` and `!` on Windows and this library
 * holds `Movie 100%.mkv`. This therefore keeps DetachedProcess's shape, with `proc_open`,
 * `bypass_shell`, file descriptors on all three streams and no `proc_close()`, and passes
 * an argv array in place of the string.
 */
final class ProcessDesktopSpawner implements DesktopSpawner
{
    /**
     * Starts a command and lets go of it.
     *
     * @return Result<null>
     */
    public function spawn(CommandLine $command): Result
    {
        // The machine running the process decides its null device, where the opener's
        // platform decides the verbs. A test asks the opener for the Windows verb table on
        // a POSIX host, and that answer says nothing about which device exists here.
        $null = HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $null, 'r'],
            1 => ['file', $null, 'a'],
            2 => ['file', $null, 'a'],
        ];

        $pipes = [];
        $process = @proc_open(
            $command->argv(),
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            return Result::commandFailure(
                'Could not start ' . $command->program() . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Not proc_close(), which waits for the child, and the child here is a media player
        // the user is about to watch a film in. The handle is released when it falls out of
        // scope, which does not wait, and DetachedProcess carries the measurements.
        return Result::success('Handed the file to ' . $command->program() . '.', LogLevel::Debug);
    }
}
