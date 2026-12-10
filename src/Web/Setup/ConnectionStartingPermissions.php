<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * The permissions a connection added later starts with: the values setup's Choices for Every
 * Connection saved last. A Jellyfin or Emby added after the Connections step is saved then holds
 * what the other servers hold, so each switch of the section reads On or Off again rather than
 * Differs by connection. A connection's own dialog still sets its permissions. A permission the
 * section never saved, as on an install whose step was saved before the section kept its choices,
 * starts as the switch shows it: on where every connection that offers it has it on, and off
 * where they all have it off or differ.
 */
readonly class ConnectionStartingPermissions
{
    /** The setting that holds them, a JSON object of each saved permission's value, on or off. */
    public const string SETTING = 'connections.starting_permissions';

    public function __construct(
        private AppSettingsRepository $settings,
        private ConnectionRegistry $connections,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The choice of each permission, keyed by {@see ConnectionChange} value: the saved one, else the
     * value every connection that offers it holds, as the section's switch shows it. A permission
     * the connections differ on, or none offers, has none. A failed read of the saved choices holds
     * none of them.
     *
     * @return array<string, bool>
     */
    public function choices(): array
    {
        $stored = $this->saved();
        $apps = array_filter(
            $this->connections->getConnections(),
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) !== ConnectionRole::MetadataProvider,
        );
        $choices = [];
        foreach (ConnectionChange::cases() as $change) {
            if (array_key_exists($change->value, $stored)) {
                $choices[$change->value] = $stored[$change->value];
                continue;
            }
            $held = array_unique(array_map(
                static fn(Connection $app): bool => $app->allows($change),
                array_filter($apps, static fn(Connection $app): bool => in_array($change, ConnectionTypeCatalog::changesOf($app->type), true)),
            ));
            if (count($held) === 1) {
                $choices[$change->value] = reset($held);
            }
        }

        return $choices;
    }

    /**
     * The choices the section saved, keyed by {@see ConnectionChange} value. A failed read holds none.
     *
     * @return array<string, bool>
     */
    private function saved(): array
    {
        $read = $this->settings->getByKey(self::SETTING)->log($this->resultHandler, __METHOD__);
        $stored = $read->isSuccess() ? ($read->getValue()['value'] ?? []) : [];
        $saved = [];
        foreach (ConnectionChange::cases() as $change) {
            if (is_array($stored) && is_bool($stored[$change->value] ?? null)) {
                $saved[$change->value] = $stored[$change->value];
            }
        }

        return $saved;
    }

    /**
     * The permissions a new connection of this type starts with on: each the type offers whose
     * saved choice is on.
     *
     * @return list<ConnectionChange>
     */
    public function onFor(string $type): array
    {
        $choices = $this->choices();

        return array_values(array_filter(ConnectionTypeCatalog::changesOf($type), static fn(ConnectionChange $change): bool => $choices[$change->value] ?? false));
    }

    /**
     * The values of the saved choices that are on, for the connection dialog, which checks them
     * on a new connection of a type that offers them.
     *
     * @return list<string>
     */
    public function onValues(): array
    {
        return array_keys(array_filter($this->choices()));
    }

    /**
     * Keeps these choices, each beside those saved before that this save leaves out. A choice no
     * save holds is not kept, so it goes on following the connections.
     *
     * @param array<string, bool> $changes on or off, keyed by {@see ConnectionChange} value
     * @return Result<bool>
     */
    public function save(array $changes): Result
    {
        $kept = $this->saved();
        foreach (ConnectionChange::cases() as $change) {
            if (array_key_exists($change->value, $changes)) {
                $kept[$change->value] = $changes[$change->value];
            }
        }

        return $this->settings->upsertJson(self::SETTING, $kept);
    }
}
