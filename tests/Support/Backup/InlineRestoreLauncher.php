<?php

declare(strict_types=1);

namespace Tests\Support\Backup;

use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Core\Models\Result;
use Tests\Support\Logging\SpyLogger;

/**
 * Runs a restore a gate page started in the background inside the test's own process, as the
 * restore's process would, so a test of a gate reads what the restore did without a process.
 */
final class InlineRestoreLauncher extends BackgroundRestoreLauncher
{
    /** @var list<array{BackgroundRestoreKind, string}> The restores started, in order. */
    public array $started = [];

    /** @param \Closure(BackgroundRestoreKind, string): void $run */
    public function __construct(private readonly \Closure $run)
    {
        parent::__construct(new SpyLogger());
    }

    public function start(BackgroundRestoreKind $kind, string $backup): Result
    {
        $this->started[] = [$kind, $backup];
        ($this->run)($kind, $backup);

        return Result::success();
    }
}
