<?php

declare(strict_types=1);

namespace App\Web\Api\HeldCalls;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\WorkPause;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use Override;

/**
 * Takes up the calls of other apps that waited, as if each arrived now, once Tabularr can take
 * them again. It is the first duty of a pass, so a call that waited for an update or for Optimize
 * Databases starts what it asks for before the schedules do.
 */
final class HeldCallsDuty implements BackgroundDuty
{
    /** How often a pass looks for a call while none is known to wait. */
    private const int TICK_SECONDS = 15;

    private ?float $lastTick = null;

    /**
     * @param \Closure(): Router $hooks Makes the routes of the hooks the first time a call waits,
     *        because their controller brings much of the web code into a process that rarely needs it.
     */
    public function __construct(
        private readonly HeldCallStore $calls,
        private readonly WorkPause $pause,
        private readonly \Closure $hooks,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'held-calls';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $taken = 0;
        foreach ($this->calls->names() as $name) {
            if ($this->pause->reason() !== null) {
                break;
            }
            $taken += $this->takeUp($name) ? 1 : 0;
        }
        $this->calls->keepRoom();

        return $taken === 0 ? Result::noOp() : Result::success(
            sprintf('Took up %s of other apps that waited while Tabularr could take none.', CountFormatter::withNoun($taken, 'call', 'calls')),
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /** Takes one call up and says whether it was answered. A call that fails is tried again at the next pass. */
    private function takeUp(string $name): bool
    {
        $held = $this->calls->take($name);
        if ($held === null) {
            return false;
        }
        $status = $this->statusOf($held['call']);
        if ($status < 500) {
            $this->calls->forget($held['name']);

            return true;
        }
        if ($held['tries'] >= HeldCallStore::TRIES) {
            $this->calls->forget($held['name']);
            $this->logger->error('A call of another app that waited could not be taken up, so what it asked for was not started. The lines before this one say why.', LogCategory::forClass(self::class));
        }

        return false;
    }

    /**
     * The status the call is answered with now. The address and the headers it came with are read
     * from `$_SERVER` far below the controller, so they stand there while it is answered.
     *
     * @param array{server: array<string, mixed>, query: array<string, mixed>, post: array<string, mixed>, headers: array<string, mixed>|null, body: string} $call
     */
    private function statusOf(array $call): int
    {
        $own = $_SERVER;
        $_SERVER = $call['server'] + $own;
        try {
            $request = Request::fromInputs($call['server'], $call['query'], $call['post'], $call['headers'], static fn(int $maxBytes): string => substr($call['body'], 0, $maxBytes));
            $response = ($this->hooks)()->dispatch($request) ?? new Response('', 404);
            foreach ($response->afterSendWork() as $work) {
                $work();
            }

            return $response->getStatusCode();
        } catch (\Throwable $throwable) {
            $this->logger->error('A call of another app that waited ended in an error: ' . $throwable->getMessage(), LogCategory::forClass(self::class));

            return 500;
        } finally {
            $_SERVER = $own;
        }
    }
}
