<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Background\BackgroundDuty;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * Deletes the unfinished tool downloads that no install goes on with, as the background runner
 * starts and once a day after that.
 *
 * A pin changes only with an update of Tabularr, and the runner starts after each one, so the part
 * of a file that is no longer pinned goes at once.
 */
final class UnfinishedDownloadsDuty implements BackgroundDuty
{
    private const float PASS_SECONDS = 86_400.0;

    private ?float $lastPass = null;

    public function __construct(
        private readonly ToolDownloadCatalog $catalog,
        private readonly OcrModelCatalog $models,
        private readonly MonotonicClock $clock,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'unfinished-downloads';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastPass === null ? 0
            : max(0, (int) ceil(self::PASS_SECONDS - ($this->clock->now() - $this->lastPass)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastPass = $this->clock->now();
        $pinned = [];
        foreach (ToolPackage::cases() as $package) {
            $pinned = [...$pinned, ...$this->catalog->find($package)?->files() ?? []];
        }
        foreach ($this->models->all() as $model) {
            $pinned[] = $model->download();
        }

        return UnfinishedDownloads::sweep($pinned, time())->withCategory(LogCategory::forClass(self::class));
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
