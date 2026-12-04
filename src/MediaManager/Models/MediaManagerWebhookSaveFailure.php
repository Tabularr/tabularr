<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * Why a media manager saved no webhook, where a caller acts on the cause rather than on the words,
 * as the move of the webhooks after a port change does. A Result carries it as its failure reason.
 */
enum MediaManagerWebhookSaveFailure: string
{
    /**
     * The app answered Tabularr's reads, but its save did not end within the wait. Sonarr, Radarr, and
     * Lidarr send a test message to the webhook's address before they save it, so a save that never
     * ends is that test getting no answer, which a firewall that drops the address's port causes.
     */
    case TestUnanswered = 'test_unanswered';

    /**
     * The app sent its test message to the webhook's address before it saved, and the test reached
     * nothing there or reached a server that refused it, so the app cannot reach Tabularr at that address.
     */
    case TestFailed = 'test_failed';
}
