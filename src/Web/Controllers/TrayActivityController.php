<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;

/**
 * `GET /ui/system/tray-activity` tells the Windows tray icon whether a task is running, so the
 * icon can step its gold cell around the grid while one is.
 *
 * The tray runs as the signed-in user, who cannot read the data folder and holds no session or
 * API token, so the route is in {@see \App\Web\Security\PublicRouteRegistry}. What keeps it
 * from being public is this controller: it answers only a request from the machine the app
 * runs on, by {@see LoopbackRelay::isOnThisComputer()}, and only with one yes or no. A request
 * relayed by a proxy nobody listed in Trusted Proxies, or by a relay on this computer that asked
 * for another host or port, is refused too.
 *
 * A refusal writes no log line. A remote caller that polls this would otherwise fill the
 * Events page, and the refusal tells it nothing.
 */
final readonly class TrayActivityController
{
    public function __construct(
        private AuthPolicyFactory   $authPolicyFactory,
        private LoopbackRelay       $loopbackRelay,
        private TaskQueueRepository $taskQueue,
        private ResultHandler       $resultHandler,
    ) {}

    /** `GET /ui/system/tray-activity` */
    public function activity(Request $request): Response
    {
        $client = $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current());
        if (!$this->loopbackRelay->isOnThisComputer($request, $client)) {
            return Response::json(['ok' => false], 403)->withHeader('Cache-Control', 'no-store');
        }

        $running = $this->taskQueue->countTotalRunningWorkers()->log($this->resultHandler, __METHOD__);
        if ($running->isFailure()) {
            return Response::json(['ok' => false], 503)->withHeader('Cache-Control', 'no-store');
        }

        return Response::json(['ok' => true, 'task_running' => $running->getValue() > 0])
            ->withHeader('Cache-Control', 'no-store');
    }
}
