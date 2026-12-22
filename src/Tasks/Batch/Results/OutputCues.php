<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Utils\Cast;

/**
 * How many cues one subtitle output of a run holds, with a note when the run left some out, which
 * the Outputs table of Staged Files shows in its Cues column and beside the output.
 *
 * `output` names the output: the file name of a subtitle file the run wrote beside the video, or
 * `#N` for the Nth subtitle track it wrote into the video, counted from 0 in the order of the
 * report's subtitle outputs. `note` is empty when the run left no cue out.
 */
final readonly class OutputCues
{
    public function __construct(
        public string $output,
        public int $cues,
        public string $note = '',
    ) {}

    /** The name of the Nth subtitle track a run wrote into the video, counted from 0. */
    public static function track(int $position): string
    {
        return '#' . $position;
    }

    /** @return array{output: string, cues: int, note?: string} */
    public function toArray(): array
    {
        return ['output' => $this->output, 'cues' => $this->cues] + ($this->note !== '' ? ['note' => $this->note] : []);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $output = $data['output'] ?? null;
        $cues = $data['cues'] ?? null;
        if (!is_string($output) || $output === '' || !is_int($cues) || $cues < 0) {
            return null;
        }

        return new self($output, $cues, Cast::toString($data['note'] ?? ''));
    }
}
