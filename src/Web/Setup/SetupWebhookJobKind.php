<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppDataRoot;

/**
 * The two places that write the webhooks Setup adds in Sonarr, Radarr, Lidarr, and Bazarr, each of
 * which runs one background job for each app, so no request waits for an app.
 */
enum SetupWebhookJobKind: string
{
    /** Save on Setup's Automation step, which adds or rewrites each checked app's webhook. */
    case Save = 'save';

    /** Update Webhooks on Settings, Status, which moves each webhook to Tabularr's new port. */
    case Move = 'move';

    /** The file of the runtime folder that holds the record of this kind's last run. */
    public function fileName(): string
    {
        return AppDataRoot::name(AppDataRoot::SETUP_WEBHOOK_JOB_FILE, $this->value);
    }
}
