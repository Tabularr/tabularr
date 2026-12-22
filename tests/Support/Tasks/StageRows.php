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

    /** @var list<array{string, string}> each line the task emitted, with its status */
    private array $emitted = [];

    /** A reporter that keeps the checklist the task declares. */
    public static function watch(): self
    {
        return new self('watch');
    }

    /** @param bool|\Closure(): bool $canceled Whether the run was canceled, or what says so as the run goes. */
    public function reporter(bool|\Closure $canceled = false): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturnCallback(static fn(): bool => is_bool($canceled) ? $canceled : $canceled());
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->emitted[] = [$status, $message];
        });
        $reporter->method('endCanceled')->willReturnCallback(function (string $line): void {
            $this->emitted[] = ['ended canceled', $line];
        });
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

    /** @return list<string> each row's count, as "2 / 2" */
    public function counts(): array
    {
        return array_map(static fn($stage): string => $stage->countLabel(), $this->snapshot()->stages);
    }

    /** @return list<list<string>> the rows of the list of what failed, each its cells */
    public function failed(): array
    {
        return $this->snapshot()->failed['rows'] ?? [];
    }

    /** @return list<array{string, string}> each line the task emitted, with its status */
    public function emitted(): array
    {
        return $this->emitted;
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
