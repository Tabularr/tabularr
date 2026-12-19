<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Deployment\PortChangeNotice;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Health\HealthAction;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Triggers\TriggerRepository;
use Override;

/**
 * Offers, on Settings, Status, to move the webhooks that Setup's Automation step added in other
 * apps to the port Tabularr serves now, after a person changed `server.port`.
 *
 * It shows while {@see PortChangeNotice} records a port change and an app holds a trigger Setup made,
 * which only Setup's save gives a connection. An app whose connection is turned off keeps it showing,
 * because its webhook may still call the old port, and the row says so; while only such apps are left
 * it has no button, because Tabularr asks no app that is turned off. It reads the record and the database and
 * asks no app, because every page's health list reads it, and the button asks each app through
 * {@see SetupWebhookPortMove}. After a move reached some apps and not others, it names only the
 * apps that are left, which the record keeps. The item is dismissable, and its fingerprint is the time of the
 * change, so a later change shows again.
 *
 * Each app tests the new port before it saves, so the move can take up to 40 seconds for each app, and
 * each app's step runs as a background job. While a job of the last move runs, which
 * {@see SetupWebhookJobs} records, the row says which apps are still asked and how long each may take,
 * and the button is disabled, so nobody starts a second move. A page drawn then, or later, shows the
 * same state, and the page draws the row again each time a job ends.
 */
final readonly class SetupWebhookPortHealthCheck implements HealthCheck
{
    public const string KEY = 'setup.webhooks_old_port';

    public function __construct(
        private PortChangeNotice $notice,
        private TriggerRepository $triggers,
        private ConnectionRegistry $connections,
        private ResultHandler $resultHandler,
        private SetupWebhookJobs $jobs,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $change = $this->notice->read();
        if ($change === null) {
            return [];
        }
        $setUp = $this->appsSetUp($change['reached']);
        if ($setUp === null) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the webhooks after the port changed', 'its list of the triggers', 'a webhook still calls the old port')];
        }
        ['on' => $apps, 'off' => $off] = $setUp;
        if ($apps === [] && $off === []) {
            return [];
        }
        $former = ListWords::joined(array_map('strval', $change['from']), 'or');
        $everyApp = [...$apps, ...$off];
        natcasesort($everyApp);
        $everyApp = array_values($everyApp);
        $to = $change['to'];
        $opening = sprintf(
            NameMark::fromStars("Tabularr's port is now %d, and the %s that *Setup*'s Automation step added to %s may still call port %s, where Tabularr no longer answers."),
            $to,
            CountFormatter::noun(count($everyApp), 'webhook', 'webhooks'),
            ListWords::joined($everyApp),
            $former,
        );
        if ($apps === []) {
            return [
                new HealthIssue(
                    key        : self::KEY,
                    severity   : HealthSeverity::Warning,
                    title      : 'Webhooks may still call the old port',
                    message    : $opening . ' ' . self::onlyOffSentences($off, $to),
                    dismissable: true,
                    fingerprint: $change['at'],
                ),
            ];
        }
        $named = ListWords::joined($apps);
        $asking = $this->asking();
        $running = $asking !== [];
        $one = count($apps) === 1;
        $moveSentence = sprintf(NameMark::fromStars('*Update Webhooks* asks %s and moves only the webhook *Setup* added to port %d.'), $one ? $named : 'each app', $to);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : 'Webhooks may still call the old port',
                message    : implode(' ', [$opening, $moveSentence, ...self::offSentence($off)]),
                dismissable: true,
                fingerprint: $change['at'],
                button     : new HealthAction(
                    SetupWebhookPortMove::URL,
                    'Update Webhooks',
                    [],
                    sprintf(NameMark::fromStars('Move the %s *Setup* added to port %d?'), $one ? 'webhook' : 'webhooks', $to),
                    sprintf(
                        NameMark::fromStars('Tabularr asks %s for the webhook named %s that *Setup* added, and moves it to port %d when it calls port %s. ')
                        . '%s gets a new token for it, and every other webhook stays as it is.',
                        $named,
                        SetupTriggers::WEBHOOK_NAME,
                        $to,
                        $former,
                        $one ? $named : 'Each app',
                    ),
                    'Not Now',
                    workingLabel: 'Updating Webhooks…',
                    workingNote: $this->workingNote($running ? $asking : $apps, $to, $running),
                    running: $running,
                ),
            ),
        ];
    }

    /**
     * What the row says while the move runs: which apps Tabularr still asks, and that each tests the
     * new port first, which can take up to 40 seconds for each app, and that each result shows here.
     *
     * @param non-empty-list<string> $apps
     */
    private function workingNote(array $apps, int $port, bool $running): string
    {
        $one = count($apps) === 1;
        $note = sprintf(
            'Tabularr is asking %s to move %s now. %s sends a test message to port %d before it saves the webhook, and Tabularr waits up to %d seconds for %s.',
            ListWords::joined($apps),
            $one ? 'its webhook' : 'their webhooks',
            $one ? $apps[0] : 'Each app',
            $port,
            SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS,
            $one ? 'it' : 'each app',
        );

        return $running ? $note . " Each app's result shows here when it ends, and leaving this page does not stop the move." : $note;
    }

    /**
     * The names of the apps whose job of the last move still runs, by name.
     *
     * @return list<string>
     */
    private function asking(): array
    {
        $run = $this->jobs->last(SetupWebhookJobKind::Move);
        if ($run === null) {
            return [];
        }
        $names = array_values(array_unique(array_map(static fn(SetupWebhookJob $job): string => $job->name, $run->inState(SetupWebhookJob::RUNNING))));
        natcasesort($names);

        return array_values($names);
    }

    /**
     * What the row adds about the apps whose connection is turned off, beside apps the button asks.
     *
     * @param list<string> $off
     * @return list<string>
     */
    private static function offSentence(array $off): array
    {
        if ($off === []) {
            return [];
        }
        $page = NameMark::of(SettingsPath::Connections->value);

        return [count($off) === 1
            ? sprintf(NameMark::fromStars('The connection to %1$s is turned off on %2$s, so *Update Webhooks* does not ask %1$s until the connection is turned on again.'), $off[0], $page)
            : sprintf(NameMark::fromStars('The connections to %1$s are turned off on %2$s, so *Update Webhooks* does not ask those apps until their connections are turned on again.'), ListWords::joined($off), $page)];
    }

    /**
     * What the row says when every app left is turned off, which leaves nothing for a button to ask.
     *
     * @param non-empty-list<string> $off
     */
    private static function onlyOffSentences(array $off, int $port): string
    {
        $page = NameMark::of(SettingsPath::Connections->value);
        if (count($off) === 1) {
            return sprintf(
                'The connection to %1$s is turned off on %2$s, so Tabularr does not ask %1$s. '
                . NameMark::fromStars('Once the connection is turned on again, this item offers *Update Webhooks*, which moves the webhook to port %3$d. ')
                . 'If Tabularr no longer uses %1$s, removing its connection there ends this item.',
                $off[0],
                $page,
                $port,
            );
        }

        return sprintf(
            'The connections to %1$s are turned off on %2$s, so Tabularr does not ask those apps. '
            . NameMark::fromStars('Once a connection is turned on again, this item offers *Update Webhooks*, which moves its webhook to port %3$d. ')
            . 'Removing the connection of an app Tabularr no longer uses ends this item for that app.',
            ListWords::joined($off),
            $page,
            $port,
        );
    }

    /**
     * The names of the apps that hold a trigger Setup made and that no move reached yet, those whose
     * connection is on, which the button asks, apart from those whose connection is turned off, each by name.
     *
     * @param list<string> $reached the keys of the connections a move already reached
     * @return array{on: list<string>, off: list<string>}|null null when the triggers do not read
     */
    private function appsSetUp(array $reached): ?array
    {
        $all = $this->triggers->listAll()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return null;
        }
        $on = [];
        $off = [];
        foreach ($all->getValue() as $trigger) {
            $connection = $trigger->connectionKey === null ? null : $this->connections->getConnection($trigger->connectionKey);
            if ($connection === null || in_array($connection->id, $reached, true)) {
                continue;
            }
            if ($connection->enabled) {
                $on[] = $connection->name;
            } else {
                $off[] = $connection->name;
            }
        }

        // By name, so every sentence of the item names the apps in the same order whatever the triggers are called.
        $on = array_values(array_unique($on));
        $off = array_values(array_unique($off));
        natcasesort($on);
        natcasesort($off);

        return ['on' => array_values($on), 'off' => array_values($off)];
    }
}
