<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\AppAddress;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookCheck;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\Web\Http\RequestTimeLimit;
use App\Web\Routing\HookRoutes;

/**
 * Asks Sonarr, Radarr, or Lidarr to send its own test message to an address of Tabularr, and answers
 * whether it reached Tabularr there, which Setup's Automation step and the trigger wizard's Set up
 * step both show.
 *
 * The test goes to `/hooks/check` with a code from {@see AddressCheckCode} as its password, so it
 * needs no token or trigger and stores nothing in the app. The app reports any answer with a
 * success as a pass, so a pass counts as {@see MediaManagerWebhookReach::Reached} only when this
 * install's hook left a receipt for the code, and the address then leads to this install.
 */
final readonly class AppReachCheck
{
    /**
     * The name the check's test message goes under. The apps refuse a test named like a
     * connection they hold, and every webhook Tabularr adds is one.
     */
    private const string CHECK_NAME = 'Tabularr Address Check';

    /**
     * The shortest time limit one app's check runs under, in seconds: a read of the app's webhook
     * template and the test the app sends, with 15 seconds for Tabularr's own work.
     */
    private const int APP_STEP_SECONDS = SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS
        + SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS + 15;

    public function __construct(
        private ConnectionRegistry        $connectionRegistry,
        private MediaManagerWebhookSetups $webhookSetups,
        private AddressCheckCode          $checkCode,
        private ResultHandler             $resultHandler,
        private RequestTimeLimit          $timeLimit,
    ) {}

    /**
     * Asks each named app to send its test message to its address, and answers what happened:
     * `reach` is a {@see MediaManagerWebhookReach} value, `invalid` for an address that cannot be
     * asked, or `unasked` when the app itself did not answer, and `detail` says why.
     *
     * @param array<string, string> $addresses connection id => the address that app calls
     * @return list<array{name: string, logo: string, address: string, reach: string, detail: string}>
     */
    public function check(array $addresses): array
    {
        $results = [];
        foreach ($addresses as $id => $address) {
            $connection = $this->connectionRegistry->getConnection((string) $id);
            $setup = $connection === null ? null : $this->webhookSetups->forType($connection->type);
            if ($connection === null || $setup === null) {
                continue;
            }
            $logo = ConnectionTypes::find($connection->type)->logo ?? '';
            $problem = AppAddress::problem($address);
            if (trim($address) === '' || $problem !== null) {
                $results[] = ['name' => $connection->name, 'logo' => $logo, 'address' => $address, 'reach' => 'invalid', 'detail' => $problem ?? 'Tabularr Address is empty.'];
                continue;
            }
            // Each app is a step of its own, so apps that answer slowly do not end the check partway.
            $checked = $this->timeLimit->step(self::APP_STEP_SECONDS, fn(): Result => $this->reach($connection, $address));
            if ($checked->isFailure()) {
                $results[] = ['name' => $connection->name, 'logo' => $logo, 'address' => $address, 'reach' => 'unasked', 'detail' => ReaderMessage::of($checked)];
                continue;
            }
            $check = $checked->getValue();
            $results[] = ['name' => $connection->name, 'logo' => $logo, 'address' => rtrim($address, '/'), 'reach' => $check->reach->value, 'detail' => $check->detail];
        }

        return $results;
    }

    /**
     * Asks one app to send its test message to the address with a fresh check code, inside the
     * caller's own step of the request's time limit. A trigger's token goes only to an address
     * whose answer is {@see MediaManagerWebhookReach::Reached}, because the app's test of a webhook
     * carries the webhook's password, and only this install answers a check code.
     *
     * @return Result<MediaManagerWebhookCheck>
     */
    public function reach(Connection $connection, string $address): Result
    {
        $setup = $this->webhookSetups->forType($connection->type);
        if ($setup === null) {
            return Result::invalidArgumentFailure('Tabularr cannot ask ' . $connection->name . ' to send a test message.', LogLevel::Notice);
        }

        $code = $this->checkCode->issue();
        $checked = $setup->check($connection, new MediaManagerWebhook(self::CHECK_NAME, rtrim($address, '/') . HookRoutes::CHECK_PATH, $code))
            ->log($this->resultHandler, __METHOD__);
        if ($checked->isFailure() || !$checked->getValue()->reached() || $this->checkCode->wasReceived($code)) {
            return $checked;
        }
        // A server that answers every request with a success passed the app's test, but only this
        // install's hook leaves a receipt, so the address leads somewhere else.
        $reason = sprintf('%s sent its test message to %s and a server answered it, but this Tabularr never received it.', $connection->name, UrlRedactor::origin($address));

        return Result::successWithObject(new MediaManagerWebhookCheck(MediaManagerWebhookReach::Refused, $reason), $reason, LogLevel::Notice);
    }

    /** The reach values a check answers, as a sentence names them after the app. */
    public static function reachLabel(string $reach): string
    {
        return match ($reach) {
            MediaManagerWebhookReach::Reached->value => 'reached Tabularr',
            MediaManagerWebhookReach::Refused->value => 'reached a server that did not answer as Tabularr',
            MediaManagerWebhookReach::NoAnswer->value => 'got no answer',
            default => 'could not be checked',
        };
    }
}
