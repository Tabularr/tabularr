<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/** A connection that went missing from config.json and whose data waits for the user's answer. */
final readonly class MissingConnection
{
    /**
     * @param string $configKey The key its row holds, which {@see ConnectionRepository::retiredKey()} makes once
     *        another service took the connection's own key.
     * @param list<ConnectionDataCount> $counts what it held when it went missing
     */
    public function __construct(
        public int $connectionId,
        public string $configKey,
        public Connection $connection,
        public array $counts,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $mark = Json::decodeArrayOrEmpty(RowCast::string($row['mark'] ?? null));
        $held = is_array($mark['counts'] ?? null) ? $mark['counts'] : [];
        $counts = [];
        foreach (ConnectionDataKind::cases() as $kind) {
            $count = Cast::toInt($held[$kind->name] ?? 0);
            if ($count > 0) {
                $counts[] = new ConnectionDataCount($kind, $count);
            }
        }
        $configKey = RowCast::string($row['config_key'] ?? null);

        return new self(
            RowCast::int($row['id'] ?? null),
            $configKey,
            new Connection(
                $configKey,
                RowCast::string($row['name'] ?? null),
                RowCast::string($row['type'] ?? null),
                RowCast::bool($row['enabled'] ?? null),
                RowCast::string($row['address'] ?? null),
                RowCast::int($row['port'] ?? null),
                RowCast::bool($row['ssl'] ?? null),
                RowCast::string($row['base_url'] ?? null),
                '',
                RowCast::string($row['web_url'] ?? null),
            ),
            $counts,
        );
    }

    /** The key the connection had in config.json. */
    public function originalKey(): string
    {
        return explode(ConnectionRepository::RETIRED_KEY_SEPARATOR, $this->configKey, 2)[0];
    }
}
