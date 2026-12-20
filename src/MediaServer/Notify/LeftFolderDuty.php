<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Repositories\MediaServerLeftFolderRepository;
use Override;

/**
 * Has a media server drop the old path of a title that Tabularr moved whole, once a read of the server saw
 * that it still lists a file there.
 *
 * {@see MediaServerNotifier::dropLeftFolder()} holds every condition and sends at most one library scan of
 * the old folder, never a metadata refresh. A pass looks at one folder, so it blocks for one read of one
 * title and one request.
 */
final class LeftFolderDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    private ?float $lastLook = null;

    public function __construct(
        private readonly MediaServerLeftFolderRepository $leftFolders,
        private readonly MediaServerNotifier $notifier,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'left-title-folders';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastLook === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastLook)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastLook = $this->clock->now();
        $listed = $this->leftFolders->listed()->log($this->resultHandler, __METHOD__);
        $first = $listed->isSuccess() ? $listed->getValue()[0] ?? null : null;
        if ($first === null) {
            return Result::noOp();
        }
        $this->notifier->dropLeftFolder($first['connection'], $first['from'], $first['to']);

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
