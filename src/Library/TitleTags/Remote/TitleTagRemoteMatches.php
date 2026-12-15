<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\UnicodeLower;

/** Resolves exact satellite values before a mapping scans titles. Each operation creates its own resolver. */
final class TitleTagRemoteMatches
{
    /** @var array<int, array{spellings: array<string, list<string>>, namesById: array<array-key, string>}> */
    private array $serverNames = [];

    public function __construct(private readonly SqliteStatementRunner $runner) {}

    /** @return Result<list<string>> */
    public function values(int $connectionId, bool $mediaServer, string $remoteKey): Result
    {
        if ($mediaServer) {
            return $this->serverValues($connectionId, $remoteKey);
        }
        // A tag number names its own tag alone, so a tag whose name is those digits is another.
        $name = ServarrTagKey::nameOf($remoteKey);
        if ($name === null) {
            return Result::successWithArray([$remoteKey]);
        }

        $rows = $this->runner->fetchAll(
            'SELECT remote_tag_id FROM mediamanager_tags
              WHERE connection_id = :connection_id AND UNICODE_LOWER(name) = :name',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':name' => [UnicodeLower::lower($name), SQLITE3_TEXT],
            ],
            'mapping remote tag ids',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $values = [];
        foreach ($rows->getValue() as $row) {
            $values[] = RowCast::string($row['remote_tag_id'] ?? null);
        }

        return Result::successWithArray(array_values(array_unique($values)));
    }

    /**
     * The label a media server link's key names, spelled as the server's catalog spells it: the
     * label whose number a key of digits is, which is how a link made before the catalog listed its
     * label can be keyed, else the catalog's label of that name in any letter case, else the key
     * itself for a label the catalog does not hold yet. A write and a read-back name the label
     * by it, because Plex takes the text it is sent as the label, and a link keyed by 77 would
     * otherwise give every title a new label called 77.
     *
     * @return Result<string>
     */
    public function serverLabel(int $connectionId, string $remoteKey): Result
    {
        if (!isset($this->serverNames[$connectionId])) {
            $loaded = $this->loadServerNames($connectionId);
            if ($loaded->isFailure()) {
                return $loaded;
            }
            $this->serverNames[$connectionId] = $loaded->getValue();
        }
        $names = $this->serverNames[$connectionId];
        // A key of digits that numbers a label names that label, even where an earlier send made a
        // label whose name is those digits.
        if (ctype_digit($remoteKey) && isset($names['namesById'][$remoteKey])) {
            return Result::successWithString($names['namesById'][$remoteKey]);
        }
        $folded = UnicodeLower::lower($remoteKey);
        foreach ($names['namesById'] as $name) {
            if (UnicodeLower::lower($name) === $folded) {
                return Result::successWithString($name);
            }
        }

        return Result::successWithString($names['namesById'][$remoteKey] ?? $remoteKey);
    }

    /** @return Result<list<string>> */
    private function serverValues(int $connectionId, string $remoteKey): Result
    {
        if (!isset($this->serverNames[$connectionId])) {
            $loaded = $this->loadServerNames($connectionId);
            if ($loaded->isFailure()) {
                return $loaded;
            }
            $this->serverNames[$connectionId] = $loaded->getValue();
        }
        $names = $this->serverNames[$connectionId];
        $folded = UnicodeLower::lower($remoteKey);
        $values = [$remoteKey, ...($names['spellings'][$folded] ?? [])];
        $catalogName = $names['namesById'][$remoteKey] ?? null;
        if ($catalogName !== null) {
            $values = [...$values, ...($names['spellings'][UnicodeLower::lower($catalogName)] ?? [])];
        }

        return Result::successWithArray(array_values(array_unique($values)));
    }

    /** @return Result<array{spellings: array<string, list<string>>, namesById: array<array-key, string>}> */
    private function loadServerNames(int $connectionId): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $catalog = $this->runner->fetchAll(
            'SELECT name, remote_tag_id FROM mediaserver_labels WHERE connection_id = :connection_id',
            $bindings,
            'mapping label catalog',
            LogCategory::forClass(self::class),
        );
        if ($catalog->isFailure()) {
            return $catalog;
        }
        $rows = $this->runner->fetchAll(
            "SELECT CAST(value.value AS TEXT) AS name
               FROM mediaserver_titles s CROSS JOIN json_each(COALESCE(s.labels_json, '[]')) value
              WHERE s.connection_id = :connection_id
              UNION SELECT name FROM mediaserver_labels WHERE connection_id = :connection_id",
            $bindings,
            'distinct satellite label spellings',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $spellings = [];
        foreach ($rows->getValue() as $row) {
            $name = RowCast::string($row['name'] ?? null);
            $spellings[UnicodeLower::lower($name)][] = $name;
        }
        $namesById = [];
        foreach ($catalog->getValue() as $row) {
            $namesById[RowCast::string($row['remote_tag_id'] ?? null)] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray(['spellings' => $spellings, 'namesById' => $namesById]);
    }
}
