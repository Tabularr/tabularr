<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Progress\StageSnapshot;
use App\Tasks\Execution\Support\TaskProgressReporter;
use PHPUnit\Framework\TestCase;

/** What a task's stage checklist held when its run ended, as the task monitor would show it. */
final class StageRows extends TestCase
{
    private ?\Closure $provider = null;

    /** A reporter that keeps the checklist the task declares. */
    public static function watch(): self
    {
        return new self('watch');
    }

    public function reporter(bool $canceled = false): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn($canceled);
        $reporter->method('setStageSnapshotProvider')->willReturnCallback(function (callable $provider): void {
            $this->provider = $provider(...);
        });

        return $reporter;
    }

    /** @return list<array{string, string, string}> each row's label, state, and note */
    public function rows(): array
    {
        return array_map(static fn($stage): array => [$stage->label, $stage->state->value, $stage->note], $this->snapshot()->stages);
    }

    /** @return array<string, int> */
    public function metrics(): array
    {
        return array_column($this->snapshot()->metrics, 'value', 'label');
    }

    private function snapshot(): StageSnapshot
    {
        $snapshot = $this->provider === null ? null : ($this->provider)();

        return $snapshot instanceof StageSnapshot ? $snapshot : StageSnapshot::empty();
    }
}
