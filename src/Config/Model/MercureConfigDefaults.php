<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * The raw `global_config.mercure_*` values as they appear in config.json, with no overlay
 * from the environment or the database.
 *
 * {@see \App\Config\Config} exposes these untouched, and {@see \App\Realtime\Mercure\MercureSettingsFactory} is
 * the one place that layers the environment, then a database setting, then this default to
 * produce the resolved {@see \App\Realtime\Mercure\MercureSettings}. Holding the raw values here rather than in
 * resolution getters on Config keeps Mercure connection resolution out of Config.
 *
 * There is no hub address. Tabularr publishes to the hub its own Caddy site serves, so
 * {@see \App\Realtime\Mercure\MercureSettingsFactory} builds the address from the port the server serves,
 * and {@see \App\Config\Migration\RetiredConfigKeysMigration} removes the `mercure_hub_url`
 * key an earlier installer wrote.
 *
 * There is no `publisherKey` or `subscriberKey` beside the jwt pair.
 * {@see \App\Config\Migration\MercureLegacyKeyMigration} deleted the
 * `mercure_publisher_key` and `mercure_subscriber_key` config.json keys after moving their
 * value into the jwt keys, and re-adding either here would resurrect the fallback read that
 * migration exists to end.
 */
final readonly class MercureConfigDefaults
{
    public function __construct(
        public string $subscribeUrl,
        #[\SensitiveParameter]
        public string $publisherJwtKey,
        #[\SensitiveParameter]
        public string $subscriberJwtKey,
        #[\SensitiveParameter]
        public string $jwt,
    ) {}
}
