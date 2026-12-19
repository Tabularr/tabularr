<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Deployment\PortChangeNotice;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Moves the webhooks that Setup's Automation step added in other apps to the port a person set in
 * `server.port`, which Settings, Status offers through {@see SetupWebhookPortHealthCheck}.
 *
 * A port change is recorded by {@see PortChangeNotice} when the start that serves the new port
 * provisions, and {@see SetupWebhookPortHealthCheck} offers the move while it waits. Each app keeps
 * calling the old port until its webhook is written again, and a person no longer has to find the
 * Automation step and save it, because one button here asks each app and moves only the webhook
 * Setup added, through {@see SetupTriggers::moveApp()}. The record is cleared once every app
 * answered, so an app that was down is offered again. Until then the record keeps the apps a move
 * reached, so the offer names only the apps that are left and the next click asks only those.
 *
 * Each app tests the new port before it saves, which can take up to 40 seconds, so the click starts a
 * background job for each app through {@see SetupWebhookJobRunner} and answers at once, and each
 * app's result shows on the page when its job ends, or when the person comes back to the page. While
 * a job of the last click runs, {@see WebhookPortMoveLock} and the record of the run let a second
 * click ask no app and move nothing. An app whose test of the new port got no answer is named with
 * that reason, because a firewall that does not allow the port holds the move, and on Windows the
 * note says that the installer moves the firewall rule named Tabularr, as the window does when the
 * port is held. An app whose connection is turned off is asked nothing and named with that reason,
 * and the offer stays until it is on again and moved.
 */
readonly class SetupWebhookPortMove
{
    /** Where the button on Settings, Status posts. */
    public const string URL = '/settings/status/update-setup-webhooks';

    /** What the button's note says when the jobs of an earlier click still run. */
    public const string ALREADY_MOVING = 'Tabularr is still moving these webhooks for an earlier click, so this click moved nothing. '
        . "Each app's result shows on this page when it ends.";

    private HostPlatform $platform;

    public function __construct(
        private PortChangeNotice $notice,
        private SetupTriggers $triggers,
        private ResultHandler $resultHandler,
        private WebhookPortMoveLock $lock,
        private SetupWebhookJobRunner $runner,
        private SetupWebhookJobs $jobs,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Starts a job for each app the move asks and answers what the page says while they run, or
     * answers what it did when no app is left to ask, as a failure while an app could not be asked,
     * which keeps the offer for the next try.
     *
     * @return Result<list<string>>
     */
    public function move(): Result
    {
        return $this->lock->whileHeld($this->startHeld(...))
            ?? Result::invalidArgumentFailure(self::ALREADY_MOVING, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
    }

    /**
     * The start, while this request holds the lock.
     *
     * @return Result<list<string>>
     */
    private function startHeld(): Result
    {
        if ($this->jobs->isRunning(SetupWebhookJobKind::Move)) {
            return Result::invalidArgumentFailure(self::ALREADY_MOVING, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }
        $change = $this->notice->read();
        if ($change === null) {
            return Result::invalidArgumentFailure('No port change waits, so no webhook was moved.', LogLevel::Notice);
        }
        $plan = $this->triggers->movePlan($change['reached'])->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            return $plan;
        }
        ['jobs' => $steps, 'off' => $off] = $plan->getValue();
        if ($steps === []) {
            if ($off !== []) {
                return Result::dependencyFailure(implode(' ', self::offLines($off)), LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
            }
            $this->notice->clear()->log($this->resultHandler, __METHOD__);

            return Result::successWithArray([], sprintf(
                NameMark::fromStars('No webhook that *Setup* added still called port %s, so none was changed.'),
                ListWords::joined(array_map('strval', $change['from']), 'or'),
            ), LogLevel::Info);
        }
        $begun = $this->runner->begin(SetupWebhookJobKind::Move, $steps, $change['to'], $off)->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure()) {
            return $begun;
        }
        if ($begun->getValue() === null) {
            return Result::invalidArgumentFailure(self::ALREADY_MOVING, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }
        // By name, as the item on the page names them.
        $names = array_map(static fn(SetupWebhookJob $job): string => $job->name, $steps);
        natcasesort($names);
        $names = array_values($names);

        return Result::successWithArray([], sprintf(
            "Tabularr is asking %s to move %s to port %d. Each app's result shows here when it ends.",
            ListWords::joined($names),
            count($names) === 1 ? 'its webhook' : 'their webhooks',
            $change['to'],
        ), LogLevel::Info);
    }

    /**
     * What the last move did, once each of its apps answered and for a day after, as a failure while
     * an app could not be asked or written to, or null when there is nothing to show.
     *
     * @return Result<list<string>>|null
     */
    public function outcome(?int $now = null): ?Result
    {
        $run = $this->jobs->shown(SetupWebhookJobKind::Move, $now);
        if ($run === null || $run->isRunning()) {
            return null;
        }
        $line = static fn(SetupWebhookJob $job): string => $job->line;
        $moved = array_map($line, $run->inState(SetupWebhookJob::DONE));
        $left = array_map($line, $run->inState(SetupWebhookJob::FAILED));
        $held = array_map(static fn(SetupWebhookJob $job): string => $job->name, $run->inState(SetupWebhookJob::HELD));
        if ($left !== [] || $held !== [] || $run->off !== []) {
            $tryAgain = $left === [] && $held === [] ? [] : [$this->tryAgain($left, $held, $run->port)];
            $said = implode(' ', [...$moved, ...$left, ...$this->heldLines($held, $run->port), ...$tryAgain, ...self::offLines($run->off)]);

            return Result::dependencyFailure($said, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }
        $said = $moved !== []
            ? implode(' ', $moved)
            : sprintf(NameMark::fromStars('No webhook that *Setup* added still called the port Tabularr served before, so none was moved to port %d.'), $run->port);

        return Result::successWithArray($moved, $said, LogLevel::Info);
    }

    /**
     * What the note says of the apps whose test of the new port got no answer: once for all of them,
     * that each tests the port before it saves and that a firewall that does not allow the port holds
     * the test, and on Windows how the firewall rule named Tabularr moves to the port.
     *
     * @param list<string> $held
     * @return list<string>
     */
    private function heldLines(array $held, int $port): array
    {
        if ($held === []) {
            return [];
        }
        $seconds = SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS;
        $lines = [count($held) === 1
            ? sprintf(
                "The webhook in %1\$s was not moved, because %1\$s did not save it within %2\$d seconds. %1\$s sends a test message to Tabularr's new port %3\$d "
                . 'before it saves a webhook, and that message got no answer, which is what happens when a firewall on the computer that runs Tabularr '
                . 'does not allow port %3$d.',
                $held[0],
                $seconds,
                $port,
            )
            : sprintf(
                "The webhooks in %1\$s were not moved, because none of those apps saved its webhook within %2\$d seconds. Each app sends a test message to "
                . "Tabularr's new port %3\$d before it saves a webhook, and those messages got no answer, which is what happens when a firewall on the "
                . 'computer that runs Tabularr does not allow port %3$d.',
                ListWords::joined($held),
                $seconds,
                $port,
            )];
        if ($this->platform->isWindows()) {
            // The rule deploy\windows\firewall-rule.ps1 added stays on the old port until the installer runs again.
            $lines[] = sprintf(
                'The Windows Firewall rule named Tabularr may still allow only the old port. Running the Tabularr installer again moves the rule to port %1$d, '
                . 'or an administrator runs this command in PowerShell: Set-NetFirewallRule -DisplayName Tabularr -LocalPort %1$d.',
                $port,
            );
        }

        return $lines;
    }

    /**
     * What the note says of the apps whose connection is turned off, which a move asks nothing, so the
     * offer stays until each is on again.
     *
     * @param list<string> $off
     * @return list<string>
     */
    private static function offLines(array $off): array
    {
        if ($off === []) {
            return [];
        }
        $page = SettingsPath::Connections->value;

        return [count($off) === 1
            ? sprintf('The webhook in %1$s was not moved, because the connection to %1$s is turned off on %2$s. Turn it on there, and Update Webhooks moves it.', $off[0], $page)
            : sprintf('The webhooks in %1$s were not moved, because their connections are turned off on %2$s. Turn them on there, and Update Webhooks moves them.', ListWords::joined($off), $page)];
    }

    /**
     * When to click again: once the port is allowed for the apps a firewall held, and once the others answer.
     *
     * @param list<string> $left
     * @param list<string> $held
     */
    private function tryAgain(array $left, array $held, int $port): string
    {
        $answer = count($left) === 1 ? 'that app answers' : 'those apps answer';
        if ($held === []) {
            return 'Try again once ' . $answer . '.';
        }

        return sprintf('Click Update Webhooks again once port %d is allowed%s.', $port, $left === [] ? '' : ' and the other ' . (count($left) === 1 ? 'app answers' : 'apps answer'));
    }
}
