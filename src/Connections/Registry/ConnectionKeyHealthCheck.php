<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Registry\ProviderAvailability;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use Override;

/**
 * Reports enabled connections that carry no usable API key.
 *
 * This needs saying out loud, because a connection without a credential does not announce
 * itself. It stays enabled, it keeps its name and address, it still appears in the
 * connections list, and every sync against it returns nothing. The user's first sign is
 * metadata that stopped arriving, which reads as a defect in the sync rather than as a
 * missing key.
 *
 * The state is reachable by ordinary use rather than by hand-editing config.json alone,
 * because the connection dialog saves an enabled connection with no key. A settings import
 * and a restore do not cause it, because both switch such a connection off. Older
 * `.config.json.template` revisions shipped the `replace-me` placeholder, which is why the
 * test is {@see Connection::hasUsableApiKey()} rather than a bare emptiness check. A
 * placeholder is a prompt rather than a credential.
 *
 * It reports one issue rather than one per connection. The fix is the same click for all of
 * them and they fail for the same reason, so a single row naming every affected connection
 * beats one row each. It also keeps {@see self::KEY} stable: a per-connection key would
 * make health rows appear and vanish as connections are renamed or removed, and the key is
 * what the UI anchors on.
 *
 * Tdarr is exempt. Its API is unauthenticated in a default install, and
 * {@see \App\Connections\Registry\ConnectionProbe} treats a keyless Tdarr as fine unless the
 * server answers 401 or 403. Warning about it would be warning about a supported
 * configuration, which is the mistake that teaches a reader to ignore the health list. The
 * exemption is {@see Connection::requiresApiKey()} rather than a list kept here, so this
 * check and {@see ProviderAvailability} cannot come to opposite conclusions about the same
 * keyless connection.
 *
 * It is cheap and non-throwing, as {@see HealthCheck} requires. {@see ConnectionRegistry}
 * reads config.json through {@see \App\Core\Cache\VersionedCache}, so this is an array
 * filter over an already-resident set. It issues no query and opens no socket. In
 * particular it does not verify that a key still works, which would be a network call per
 * connection on the request path behind the topbar badge.
 */
final class ConnectionKeyHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI can target it. */
    private const string KEY = 'connections.missing_api_key';

    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $missing = array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections(),
            static fn(Connection $connection): bool => $connection->lacksApiKey(),
        ));
        if ($missing === []) {
            return [];
        }

        return [
            new HealthIssue(
                key: self::KEY,
                severity: HealthSeverity::Warning,
                title: count($missing) === 1
                    ? 'A connection has no API key'
                    : count($missing) . ' connections have no API key',
                message: $this->message($missing),
                actionUrl: '/settings/connections',
                actionLabel: 'Open connections',
            ),
        ];
    }

    /**
     * Name the connections, then say what it costs and the two fixes.
     *
     * The names are the point: "a connection is missing its key" sends the user to compare
     * every row on the settings page against its service. A connection labeled `name` is
     * what they see in that list, so it is what this says.
     *
     * @param non-empty-list<Connection> $missing
     */
    private function message(array $missing): string
    {
        $one = count($missing) === 1;

        return sprintf(
            '%s %s enabled but %s no API key, so every sync against %s returns nothing. '
            . 'Enter the key on the connection, or switch the connection off.',
            ucfirst(MissingApiKeyText::subject($missing)),
            $one ? 'is' : 'are',
            $one ? 'has' : 'have',
            $one ? 'it' : 'them',
        );
    }
}
