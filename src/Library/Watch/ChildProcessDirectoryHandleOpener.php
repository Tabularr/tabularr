<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerChild;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\WindowsLongPath;

/**
 * Opens the roots from one short-lived PHP child, which duplicates each handle into this
 * process and prints one line per root, as {@see Kernel32DirectoryChanges::OPENER_SCRIPT}
 * describes. The answers come back on a socket, because `stream_select()` waits on a socket
 * and not on a Windows process pipe.
 *
 * The child prints {@see PathAnswerChild::READY} once it has started, before it opens any root.
 * A child that has not started within {@see SettingsRegistry::CHILD_START_SECONDS} is ended, and
 * every root fails with {@see DirectoryHandleOpener::NOT_STARTED}, which blames the start and not
 * a root. Measured on 2026-11-12 with three busy processes per core, the opener's PHP took over
 * 10 s to start for 64 of 240 children. A child that started and then prints nothing for
 * PATIENCE_SECONDS is ended, and every root it has not answered for fails with
 * {@see DirectoryHandleOpener::NOT_ANSWERED}. A handle it duplicated
 * and never reported stays open in this process until it exits, which the share modes of
 * the open make harmless to renames and deletes.
 */
final class ChildProcessDirectoryHandleOpener implements DirectoryHandleOpener
{
    /**
     * How long a started child may print nothing before it is ended. A silent share leaves the
     * scope through the duty's presence check well before an open there would finish.
     */
    public const float PATIENCE_SECONDS = 10.0;

    /** @var list<string> */
    private array $paths = [];

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $output = null;

    private string $buffer = '';

    private int $answered = 0;

    private bool $gaveUp = false;

    /** Whether the child has printed anything, which it does first once it has started. */
    private bool $started = false;

    /** The monotonic time of the start or of the last output, in nanoseconds. */
    private int|float $lastOutputAt = 0;

    /**
     * @param non-empty-list<string> $php The PHP CLI, as {@see PhpCliCommand::prefix()} names it.
     * @param ?string $ini The php.ini the child loads, so it has FFI when this process does.
     * @param string $script The child's code, which a test replaces with prepared answers.
     * @param float $startSeconds How long the child has to start. A test passes less.
     */
    public function __construct(
        private readonly array  $php,
        private readonly ?string $ini,
        private readonly string $script = Kernel32DirectoryChanges::OPENER_SCRIPT,
        private readonly float  $patienceSeconds = self::PATIENCE_SECONDS,
        private readonly float  $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ) {}

    /** The opener this process runs, with its own interpreter and php.ini. */
    public static function forThisProcess(): self
    {
        $ini = php_ini_loaded_file();

        return new self(PhpCliCommand::prefix(), is_string($ini) ? $ini : null);
    }

    #[\Override]
    public function start(array $paths): bool
    {
        $this->stop();
        $this->paths = $paths;
        $this->buffer = '';
        $this->answered = 0;
        $this->gaveUp = false;
        $this->started = false;

        $command = CommandLine::fromPrefix($this->php);
        if ($this->ini !== null) {
            $command = $command->with('-c', $this->ini);
        }
        $command = $command->with('-r', PathAnswerChild::PHP_READY . ' ' . $this->script, '--', (string) getmypid())
            ->withAll(array_map(static fn(string $path): string => WindowsLongPath::forToolArgument($path, true), $paths));

        $nullDevice = HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['socket'],
            2 => ['file', $nullDevice, 'w'],
        ];
        $pipes = [];
        $process = @proc_open($command->argv(), $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process) || !isset($pipes[1]) || !is_resource($pipes[1])) {
            $this->gaveUp = true;

            return false;
        }
        stream_set_blocking($pipes[1], false);
        $this->process = $process;
        $this->output = $pipes[1];
        $this->lastOutputAt = hrtime(true);

        return true;
    }

    #[\Override]
    public function answers(float $timeoutSeconds): array
    {
        if ($this->output === null || !$this->isPending()) {
            return [];
        }

        $deadline = hrtime(true) + (int) (max(0.0, $timeoutSeconds) * 1e9);
        while (true) {
            $answers = $this->readAnswers();
            if ($answers !== [] || $this->output === null) {
                return $answers;
            }
            $now = hrtime(true);
            $patience = $this->started ? $this->patienceSeconds : $this->startSeconds;
            if (($now - $this->lastOutputAt) / 1e9 >= $patience) {
                $this->stop();

                return $this->giveUp($this->started ? self::NOT_ANSWERED : self::NOT_STARTED);
            }
            $wait = min(($deadline - $now) / 1e9, $patience - ($now - $this->lastOutputAt) / 1e9);
            if ($wait <= 0) {
                return [];
            }
            $read = [$this->output];
            $write = null;
            $except = null;
            $seconds = (int) $wait;
            if (@stream_select($read, $write, $except, $seconds, (int) (($wait - $seconds) * 1e6)) === false) {
                usleep(50_000);
            }
        }
    }

    #[\Override]
    public function isPending(): bool
    {
        return !$this->gaveUp && $this->answered < count($this->paths);
    }

    #[\Override]
    public function stop(): void
    {
        if ($this->process !== null && $this->output !== null) {
            PathAnswerChild::end([['process' => $this->process, 'output' => $this->output]]);
        }
        $this->process = null;
        $this->output = null;
    }

    /**
     * The complete answer lines the child has printed so far. An end of output before every
     * root answered fails the rest with {@see DirectoryHandleOpener::ENDED}.
     *
     * @return list<array{handle: int, error: int}>
     */
    private function readAnswers(): array
    {
        $output = $this->output;
        if ($output === null) {
            return [];
        }
        $chunk = @fread($output, 8192);
        $ended = $chunk === false || ($chunk === '' && feof($output));
        if (is_string($chunk) && $chunk !== '') {
            $this->buffer .= $chunk;
            $this->lastOutputAt = hrtime(true);
            $this->started = true;
        }

        $answers = [];
        while ($this->answered < count($this->paths) && ($newline = strpos($this->buffer, "\n")) !== false) {
            $line = trim(substr($this->buffer, 0, $newline));
            $this->buffer = substr($this->buffer, $newline + 1);
            $answers[] = self::parse($line);
            $this->answered++;
        }
        if ($this->answered >= count($this->paths)) {
            $this->stop();
        } elseif ($ended) {
            $this->stop();
            $answers = [...$answers, ...$this->giveUp(self::ENDED)];
        }

        return $answers;
    }

    /**
     * Fails every root not yet answered with `$error`.
     *
     * @return list<array{handle: int, error: int}>
     */
    private function giveUp(int $error): array
    {
        $this->gaveUp = true;
        $remaining = count($this->paths) - $this->answered;
        $this->answered = count($this->paths);

        return array_fill(0, max(0, $remaining), ['handle' => -1, 'error' => $error]);
    }

    /** @return array{handle: int, error: int} */
    private static function parse(string $line): array
    {
        if (preg_match('/^(-?\d+) (\d+)$/', $line, $match) !== 1) {
            return ['handle' => -1, 'error' => self::ENDED];
        }
        $handle = (int) $match[1];
        $error = (int) $match[2];

        return $handle > 0 && $error === 0 ? ['handle' => $handle, 'error' => 0] : ['handle' => -1, 'error' => $error === 0 ? self::ENDED : $error];
    }
}
