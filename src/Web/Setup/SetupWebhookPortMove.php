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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Moves the webhooks that Setup's Automation step added in other apps to the port a person set in
 * `server.port`, which Settings, Status offers through {@see SetupWebhookPortHealthCheck}.
 *
 * A port change is recorded by {@see PortChangeNotice} when the start that serves the new port
 * provisions, and {@see SetupWebhookPortHealthCheck} offers the move while it waits. Each app keeps calling the old port until its webhook is written again, and a person
 * no longer has to find the Automation step and save it, because one button here asks each app and
 * moves only the webhook Setup added, through {@see SetupTriggers::moveToPort()}. The record is
 * cleared once every app answered, so an app that was down is offered again. Until then the record
 * keeps the apps a move reached, so the offer names only the apps that are left and the next click
 * asks only those.
 *
 * Each app tests the new port before it saves, so a move can take up to 40 seconds for each app, and
 * {@see WebhookPortMoveLock} lets only one move run: a second click, or a click on the page drawn again
 * after a reload, asks no app and moves nothing while the first runs. An app whose test of the new port
 * got no answer is named with that reason, because a firewall that does not allow the port holds the
 * move, and on Windows the note says that the installer moves the firewall rule named Tabularr, as
 * the window does when the port is held. An app whose connection is turned off is asked nothing and
 * named with that reason, and the offer stays until it is on again and moved.
 */
readonly class SetupWebhookPortMove
{
    /** Where the button on Settings, Status posts. */
    public const string URL = '/settings/status/update-setup-webhooks';

    /** What the button's note says when another move holds {@see WebhookPortMoveLock}. */
    public const string ALREADY_MOVING = 'Tabularr is already moving these webhooks for an earlier click, so this click moved nothing. '
        . 'Reload this page in a minute to see whether they moved.';

    private HostPlatform $platform;

    public function __construct(
        private PortChangeNotice $notice,
        private SetupTriggers $triggers,
        private ResultHandler $resultHandler,
        private WebhookPortMoveLock $lock,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * Moves the webhooks and answers what it did, as a failure while an app could not be asked or
     * written to, which keeps the offer for the next try.
     *
     * @return Result<list<string>>
     */
    public function move(): Result
    {
        return $this->lock->whileHeld($this->moveHeld(...))
            ?? Result::invalidArgumentFailure(self::ALREADY_MOVING, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
    }

    /**
     * The move, while this request holds the lock.
     *
     * @return Result<list<string>>
     */
    private function moveHeld(): Result
    {
        $change = $this->notice->read();
        if ($change === null) {
            return Result::invalidArgumentFailure('No port change waits, so no webhook was moved.', LogLevel::Notice);
        }
        $outcome = $this->triggers->moveToPort($change['from'], $change['to'], $change['reached'])->log($this->resultHandler, __METHOD__);
        if ($outcome->isFailure()) {
            return $outcome;
        }
        ['moved' => $moved, 'left' => $left, 'held' => $held, 'off' => $off, 'reached' => $reached] = $outcome->getValue();
        if ($left !== [] || $held !== [] || $off !== []) {
            $this->notice->markReached($reached)->log($this->resultHandler, __METHOD__);
            $tryAgain = $left === [] && $held === [] ? [] : [$this->tryAgain($left, $held, $change['to'])];
            $said = implode(' ', [...$moved, ...$left, ...$this->heldLines($held, $change['to']), ...$tryAgain, ...self::offLines($off)]);

            return Result::dependencyFailure($said, LogLevel::Notice)->withFailureReason(MessageAudience::Reader);
        }
        $this->notice->clear()->log($this->resultHandler, __METHOD__);
        $said = $moved !== []
            ? implode(' ', $moved)
            : sprintf('No webhook that Setup added still called port %s, so none was changed.', ListWords::joined(array_map('strval', $change['from']), 'or'));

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
