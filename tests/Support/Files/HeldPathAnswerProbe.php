<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use Override;

/**
 * A {@see PathAnswerProbe} a test can hold, standing in for a share that does not answer.
 *
 * A path given a count stays silent for that many silences and then answers. A silence is
 * counted rather than waited, so the n-th one reports n times the patience. Every other
 * path answers at once. {@see hold()} changes a path's count from the next ask on, for a share
 * that goes silent part way through a test. A probe made with `$started` false leaves every
 * path unchecked, as a child that did not start does. It records what it was asked and every
 * silence it reported.
 */
final class HeldPathAnswerProbe implements PathAnswerProbe
{
    /** @var list<array{paths: list<string>, patience: float}> */
    public array $asked = [];

    /** @var list<float> The time to start each ask gave the child, in order. */
    public array $starts = [];

    /** @var list<array{0: string, 1: float}> */
    public array $silences = [];

    /** @var list<string> The paths reported as answered, in order. */
    public array $answered = [];

    /**
     * @param array<string, int> $held The number of silences each held path keeps before it
     *                                 answers. `PHP_INT_MAX` holds it for as long as the
     *                                 caller keeps waiting.
     */
    public function __construct(
        private array         $held = [],
        private readonly bool $started = true,
    ) {}

    /** Gives `$path` `$silences` silences at each ask from now on, as the constructor does. */
    public function hold(string $path, int $silences): void
    {
        $this->held[$path] = $silences;
    }

    #[Override]
    public function await(
        array    $paths,
        float    $patienceSeconds,
        \Closure $onSilence,
        float    $startSeconds = SettingsRegistry::CHILD_START_SECONDS,
    ): PathAnswers {
        $paths = array_values($paths);
        $this->asked[] = ['paths' => $paths, 'patience' => $patienceSeconds];
        $this->starts[] = $startSeconds;
        if (!$this->started && $paths !== []) {
            return PathAnswers::notStarted($paths);
        }
        foreach ($paths as $index => $path) {
            $silences = $this->held[$path] ?? 0;
            for ($silence = 1; $silence <= $silences; $silence++) {
                $silent = $silence * $patienceSeconds;
                $this->silences[] = [$path, $silent];
                if (!$onSilence($path, $silent)) {
                    return PathAnswers::silent(array_slice($paths, $index));
                }
            }
            $this->answered[] = $path;
        }

        return PathAnswers::answered();
    }
}
