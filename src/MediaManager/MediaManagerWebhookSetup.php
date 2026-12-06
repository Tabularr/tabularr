<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookCheck;

/**
 * Tests and writes the Webhook connection a media manager calls this app through.
 *
 * Setup's Automation step uses it. The check sends the app's own test message, the call its
 * Test button makes, and stores nothing in the app. The write adds the Webhook, or updates the
 * one of the same name, with the import and upgrade events checked, and the rename event checked
 * only when the webhook's `renames` says so, which is for a webhook that starts a library scan.
 * A new webhook has every other event unchecked, and an updated one keeps the events the user
 * checked in it. The trigger wizard lists the webhooks to find the one it added for a trigger,
 * and removes it when the trigger is deleted.
 */
interface MediaManagerWebhookSetup extends ConnectionPort
{
    /** @return list<string> the events the write checks, in the app's own words */
    public function checkedEvents(string $type): array;

    /**
     * Asks the app to send its test message to the webhook's URL. Nothing is saved in the app.
     *
     * @return Result<MediaManagerWebhookCheck> a failure when the app itself could not be asked
     */
    public function check(Connection $connection, MediaManagerWebhook $webhook): Result;

    /**
     * Adds the webhook to the app, or updates the Webhook connection of the same name. The app
     * sends its test message before it saves, so a webhook whose URL does not answer is refused.
     *
     * @return Result<null>
     */
    public function install(Connection $connection, MediaManagerWebhook $webhook): Result;

    /**
     * The URL of the app's Webhook connection named `$name`, or an empty string when it holds
     * none.
     *
     * @return Result<string>
     */
    public function installedUrl(Connection $connection, string $name): Result;

    /**
     * The app's Webhook connections, each by its id in the app, its name, and its URL.
     *
     * @return Result<list<array{id: int, name: string, url: string}>>
     */
    public function webhooks(Connection $connection): Result;

    /**
     * Removes the app's Webhook connection with this id, which `$name` names in the messages.
     *
     * @return Result<null>
     */
    public function remove(Connection $connection, int $id, string $name): Result;
}
