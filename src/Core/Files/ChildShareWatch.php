<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * A `bin/disk-answer.php` child kept past its request's patience, read without waiting.
 *
 * The child writes `{"done":true}` only after every answer, and it passes on a false answer only
 * once its share root answers, so the line says the share answers again. A child that ends
 * without it gave up on the share.
 */
final class ChildShareWatch implements ShareWatch
{
    /** The line a child writes after its last answer. */
    private const string DONE = '{"done":true}';

    private bool $ended = false;

    /**
     * @param resource $process
     * @param resource $output The child's output, set not to block.
     * @param string $buffer Output already read that ends in no newline.
     */
    public function __construct(
        private readonly mixed $process,
        private readonly mixed $output,
        private string $buffer = '',
    ) {}

    #[\Override]
    public function poll(): ?bool
    {
        if ($this->ended) {
            return false;
        }
        // The child writes its answers and a space each quarter second, so a read ends soon.
        while (true) {
            $chunk = @fread($this->output, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->buffer .= $chunk;
            $newline = strrpos($this->buffer, "\n");
            if ($newline === false) {
                continue;
            }
            foreach (explode("\n", substr($this->buffer, 0, $newline)) as $line) {
                if (trim($line) === self::DONE) {
                    return true;
                }
            }
            $this->buffer = substr($this->buffer, $newline + 1);
        }
        if (trim($this->buffer) === self::DONE) {
            return true;
        }

        return feof($this->output) ? false : null;
    }

    #[\Override]
    public function pid(): int
    {
        return $this->ended ? 0 : proc_get_status($this->process)['pid'];
    }

    #[\Override]
    public function end(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;
        PathAnswerChild::end([['process' => $this->process, 'output' => $this->output]]);
    }
}
