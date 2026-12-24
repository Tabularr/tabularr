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
 * that it still lists a file there, or soon after the run for a title one of whose videos has an identical
 * copy, because only of such a video does a server keep the old path.
 *
 * {@see MediaServerNotifier::dropLeftFolder()} holds every condition and sends at most one library scan of
 * the old folder, never a metadata refresh. A pass goes on to the next folder until it sent one library
 * scan or a second has gone by, so it blocks for that second, one read of one title, and one request.
 */
final class LeftFolderDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long a pass goes on asking about folders the server needs no library scan of. */
    private const float ASKING_SECONDS = 1.0;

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
        $due = $this->leftFolders->due()->log($this->resultHandler, __METHOD__);
        if (!$due->isSuccess() || $due->getValue() === []) {
            return Result::noOp();
        }
        foreach ($due->getValue() as $folder) {
            if ($this->notifier->dropLeftFolder($folder['connection'], $folder['from'], $folder['to'])
                || $this->clock->now() - $this->lastLook >= self::ASKING_SECONDS) {
                break;
            }
        }

        return Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
