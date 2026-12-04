<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * An ACL entry denying this account reads of one file, set through `icacls` and lifted by
 * {@see lift()}, so a test can open a file the way an access-denied library file refuses.
 */
final class WindowsReadDeny
{
    private bool $active = true;

    private function __construct(private readonly string $path) {}

    /**
     * Denies this account reads of `$path`, or returns the reason `icacls` refused.
     *
     * @param string $rights The rights as `icacls` spells them. `R` and `F` refuse every open of
     *                       the file, and `RD` refuses its contents alone.
     */
    public static function deny(string $path, string $rights = 'R'): self|string
    {
        $refusal = self::icacls($path, '/deny', getenv('USERNAME') . ':(' . $rights . ')');

        return $refusal === '' ? new self($path) : $refusal;
    }

    public function lift(): void
    {
        if (!$this->active) {
            return;
        }
        $this->active = false;
        self::icacls($this->path, '/remove:d', (string) getenv('USERNAME'));
    }

    public function __destruct()
    {
        $this->lift();
    }

    /** Runs `icacls`, and returns '' on success and its output otherwise. */
    private static function icacls(string $path, string $verb, string $argument): string
    {
        $process = proc_open(['icacls', str_replace('/', '\\', $path), $verb, $argument], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return 'icacls did not start';
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 ? '' : 'icacls ' . $verb . ' failed: ' . $output;
    }
}
