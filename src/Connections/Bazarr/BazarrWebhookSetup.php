<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhook;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetup;

/**
 * Reads and writes Bazarr's external webhook, which Bazarr shows under Settings, General,
 * External Integrations in 1.5.4 to 1.6.0 and under Settings, Application, General, Incoming
 * Webhooks from 1.6.1, and keeps as `general.use_external_webhook`,
 * `general.external_webhook_url`, `general.external_webhook_username`, and
 * `general.external_webhook_password` in every one of them.
 *
 * Bazarr sends Basic credentials only when both the username and the password are saved
 * (`utilities/autopulse_webhook.py`, `_get_webhook_auth`), and Tabularr's hooks take Basic with
 * the username `token` and the trigger's token as the password, so both are written. The
 * settings are saved through `POST /api/system/settings` with the same form fields Bazarr's own
 * settings page posts, which changes only the fields it names.
 */
final readonly class BazarrWebhookSetup implements SubtitleManagerWebhookSetup
{
    /** The username Tabularr's hooks read a Basic token under. */
    private const string BASIC_USERNAME = 'token';

    public function __construct(private BazarrApi $api) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function installed(Connection $connection): Result
    {
        $settings = $this->api->get($connection, 'system/settings');
        if ($settings->isFailure()) {
            return $settings;
        }
        $general = $settings->getValue()['general'] ?? null;
        $general = is_array($general) ? $general : [];
        $url = trim(Cast::toString($general['external_webhook_url'] ?? ''));
        $enabled = in_array($general['use_external_webhook'] ?? false, [true, 1, '1', 'true', 'True'], true);
        if ($url === '' && !$enabled) {
            return Result::successWithNullableObject(null, SubtitleManagerWebhook::class, 'Bazarr calls no webhook.', LogLevel::Debug);
        }

        return Result::successWithObject(new SubtitleManagerWebhook($url, $enabled), 'Read Bazarr\'s webhook.', LogLevel::Debug);
    }

    public function install(Connection $connection, string $url, #[\SensitiveParameter] string $token): Result
    {
        return $this->api->postForm($connection, 'system/settings', [
            'settings-general-use_external_webhook' => 'true',
            'settings-general-external_webhook_url' => $url,
            'settings-general-external_webhook_username' => self::BASIC_USERNAME,
            'settings-general-external_webhook_password' => $token,
        ]);
    }
}
