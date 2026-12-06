<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Lifecycle\PowerAction;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\RunningTaskInspector;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `POST /ui/system/power/restart`, `/shutdown` and `/quit` serve the topbar system
 * menu's power actions and App mode's window close.
 *
 * Restart does not mean this process restarts itself. It cannot, and measuring that was
 * the first thing this feature did. {@see PowerIntentFile} has the numbers. It means
 * recording the intent, telling the browser it was recorded, and letting the supervisor
 * watching this deployment stop the server and start a fresh one. Everything
 * platform-specific lives out there, in `deploy/run-app.sh` and `deploy/run-app.ps1`, and
 * in a Docker entrypoint and the packaged executable's launcher, so this controller has
 * the same shape on every target.
 *
 * So the response is not a promise that the app went down. It is a promise that the intent
 * is on disk. The overlay the browser then shows watches `/api/health` for the server going
 * away and coming back, because only the network can answer that.
 *
 * These are POST only. They are POST for the reason `/logout` is POST: cookies on this
 * host are not scoped by port, described in docs/SECURITY.md, so any page sharing the jar
 * reaches a GET with an `<img>` tag.
 *
 * Neither route is in {@see \App\Web\Security\PublicRouteRegistry} or in
 * {@see \App\Web\Security\CsrfExemptRouteRegistry}, so `AuthGuard` and
 * {@see \App\Web\Security\CsrfGuard} both gate them before the router sees them.
 */
class PowerController
{
    public function __construct(
        private readonly PowerIntentFile      $powerIntentFile,
        private readonly RunningTaskInspector $runningTasks,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
    ) {}

    /** `POST /ui/system/power/restart` */
    public function restart(Request $request): Response
    {
        return $this->requestPower($request, PowerAction::Restart);
    }

    /** `POST /ui/system/power/shutdown` */
    public function shutdown(Request $request): Response
    {
        return $this->requestPower($request, PowerAction::Shutdown);
    }

    /**
     * `POST /ui/system/power/quit` serves App mode's window close.
     *
     * It writes the shutdown intent {@see self::shutdown()} writes, with a check for
     * running work in front of it, because the two actions are reached in different frames
     * of mind. Shut down is a press of a red menu item by someone who means it. Quit is
     * closing a window, the most reflexive action a desktop app has, and a library scan
     * killed halfway through is work the user has to notice and redo.
     *
     * So this refuses while anything is running and names what is running, and
     * `TabularrShell.exe` turns that into a dialog offering Quit anyway, Keep running in
     * the background, or Cancel. `force=1` is what the first of those sends back, and
     * nothing else in the app sets it.
     *
     * It fails closed. A database error refuses too, with the shape a busy answer has. Not
     * finding out whether anything is running is not the same as nothing running, and the
     * user still has Quit anyway in front of them, so the safe direction costs a click and
     * the unsafe one costs an interrupted scan.
     *
     * The check belongs on this side of the wire rather than in the shell. The shell
     * cannot read the job table, and a check it made by polling a status endpoint would
     * race the answer it acted on. Here the refusal and the intent write are the same
     * request.
     */
    public function quit(Request $request): Response
    {
        if ($request->getBoolInput('force', false)) {
            $this->logger->notice('Quit forced; not checking for running tasks.', LogCategory::forClass(self::class));

            return $this->declarePower(PowerAction::Shutdown, 'quit');
        }

        $running = $this->runningTasks->runningLabels()->log($this->resultHandler, __METHOD__);

        if ($running->isFailure()) {
            return Response::json([
                'ok'    => false,
                'busy'  => true,
                'tasks' => '',
                'error' => 'Could not check whether any tasks are running, so Tabularr was not stopped. '
                    . 'Quitting during a library scan or a conversion interrupts it.',
            ], 409);
        }

        /** @var list<string> $labels */
        $labels = $running->getValue();
        if ($labels !== []) {
            $described = $this->runningTasks->describe($labels);
            $this->logger->info('Quit refused: ' . $described . ' running.', LogCategory::forClass(self::class));

            return Response::json([
                'ok'    => false,
                'busy'  => true,
                'tasks' => $described,
                'error' => $described . ' still running. Quitting now interrupts that work.',
            ], 409);
        }

        return $this->declarePower(PowerAction::Shutdown, 'quit');
    }

    /**
     * The one implementation both menu actions share: authorise, then declare.
     *
     * `quit()` does its own authorisation because it has work to do between the two halves,
     * which is why the declaring half is a method of its own rather than the tail of this
     * one.
     */
    private function requestPower(Request $request, PowerAction $action, string $reportedAction = ''): Response
    {
        return $this->declarePower($action, $reportedAction);
    }

    /**
     * Check there is someone to act on the intent, persist it, and report.
     *
     * @param string $reportedAction what to call this in the response, when the caller's
     *                               word for it differs from the supervisor's. Quit writes a
     *                               `shutdown` intent, because that is the only vocabulary
     *                               `run-app.ps1` has, and the browser asked to quit, so a
     *                               response saying `shutdown` would have the shell reporting
     *                               something the user did not press.
     */
    private function declarePower(PowerAction $action, string $reportedAction = ''): Response
    {
        // Refused rather than attempted: with nobody watching the intent file, writing
        // one would leave the app running while the UI said it was restarting. The menu
        // already renders these items disabled in this case, so reaching here means the
        // deployment is misconfigured (or someone called the endpoint by hand) and the
        // log line is worth having.
        if (!LifecycleSupervision::isSupervised()) {
            $this->logger->notice(sprintf(
                '%s refused: no supervisor (%s is not set).',
                $action->value,
                LifecycleSupervision::SUPERVISED_ENV,
            ), LogCategory::forClass(self::class));

            return Response::json([
                'ok'    => false,
                'error' => 'Tabularr was started without a supervisor, so it cannot restart or shut itself '
                    . 'down. Stop it the way it was started.',
            ], 409);
        }

        $declared = $this->powerIntentFile
            ->declareIntent($action)
            ->log($this->resultHandler, __METHOD__);

        // A restart whose intent did not reach disk is a shutdown: the supervisor would
        // stop the server, find no instruction, and stay down. So a write failure is
        // reported as a failure, nothing else happens, and the app keeps running.
        if ($declared->isFailure()) {
            return Response::json([
                'ok'    => false,
                'error' => 'The ' . $action->label() . ' request could not be recorded. '
                    . 'The server log has the reason.',
            ], 500);
        }

        $this->logger->info(sprintf('%s requested.', LogText::name($action->label())), LogCategory::forClass(self::class));

        return Response::json([
            'ok'     => true,
            'action' => $reportedAction !== '' ? $reportedAction : $action->value,
        ]);
    }
}
