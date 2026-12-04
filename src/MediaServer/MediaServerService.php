<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScopeCosts;
use App\Connections\Registry\ConnectionTypes;

/**
 * The `service` discriminator carried by every `mediaserver_*` satellite row.
 *
 * The column is denormalized although it is derivable through `connections.type`, so
 * filters and winning-row subqueries say `WHERE service = 'plex'` with no join, which is
 * cheaper and is the discipline a kind-discriminated shared table needs. It is safe because
 * a connection's type is immutable after creation and each sync stamps the service of the
 * connection it walks on every write, so a connection-scoped sweep is service-safe on its own.
 *
 * There is one instance per media server type in {@see ConnectionTypes}, and its `value` is
 * the type string, so `===`, `in_array()` and `match` compare two services. A service exists
 * only for a type of the media server role, which is what makes inlining
 * {@see sqlLiteral()} into static SQL rather than binding it safe, since the catalog refuses
 * a type that is not lowercase letters and digits. The instances hold only their value and
 * read the catalog when asked, so they carry no state between worker requests.
 */
final class MediaServerService
{
    /** @var array<string, self> */
    private static array $instances = [];

    private function __construct(public readonly string $value) {}

    /**
     * The service of a media server type.
     *
     * Any other type throws, as an enum's `from()` does, because a caller that names a type
     * knows it is a media server. A type read from storage goes through {@see tryFrom()}.
     */
    public static function from(string $type): self
    {
        return self::tryFrom($type) ?? throw new \ValueError('"' . $type . '" is not a media server connection type.');
    }

    /** The service of a media server type, or null for any other string. */
    public static function tryFrom(string $type): ?self
    {
        if (ConnectionTypes::find($type)?->role !== ConnectionRole::MediaServer) {
            return null;
        }

        return self::$instances[$type] ??= new self($type);
    }

    /**
     * Every media server, in the catalog's order, which is the default precedence order.
     *
     * @return list<self>
     */
    public static function cases(): array
    {
        return array_map(self::from(...), ConnectionRole::MediaServer->types());
    }

    /**
     * This service as a single-quoted SQL literal, for inlining into a static fragment such
     * as a winning-row subquery, an EXISTS predicate or a catalog join.
     */
    public function sqlLiteral(): string
    {
        return "'" . $this->value . "'";
    }

    /**
     * The service's display name, as it appears in a column-builder group heading such as
     * "Plex Title", or in a connection form. It is the descriptor's label, in the brand's
     * own casing.
     */
    public function label(): string
    {
        return ConnectionTypes::find($this->value)->label ?? $this->value;
    }

    /**
     * The stem of the SQL aliases the media table gives this service's satellite rows, such
     * as `p` for Plex, whose title grain is `pt`. A type that declares none uses its own name.
     */
    public function tableAlias(): string
    {
        return ConnectionTypes::find($this->value)->tableAlias ?? $this->value;
    }

    /** The detail panel's label for this service's item handle. */
    public function remoteIdLabel(): string
    {
        return ConnectionTypes::find($this->value)->remoteIdLabel ?? 'Item ID';
    }

    /**
     * Whether this service's sync writes a title's cast, which a credit with no provider
     * connection then holds.
     */
    public function writesCast(): bool
    {
        return ConnectionTypes::find($this->value)->writesCast ?? false;
    }

    /**
     * What the GUID of an item begins with whose values may come from an NFO file, or none for a
     * service whose GUIDs say nothing of it.
     *
     * @return list<string>
     */
    public function nfoGuidPrefixes(): array
    {
        return ConnectionTypes::find($this->value)->nfoGuidPrefixes ?? [];
    }

    /** Whether the service reads an album's `album.nfo`. Jellyfin does, and Plex and Emby do not. */
    public function readsAlbumNfo(): bool
    {
        return ConnectionTypes::find($this->value)->readsAlbumNfo ?? false;
    }

    /** This service's measured costs of fetching one item by id and of walking one file. */
    public function scopeCosts(): ConnectionScopeCosts
    {
        return ConnectionTypes::find($this->value)->scopeCosts ?? new ConnectionScopeCosts();
    }

    /** Whether the GUID starts with a declared internal scheme followed by `://`, ignoring case. */
    public function isInternalGuid(string $guid): bool
    {
        $guid = strtolower($guid);
        foreach (ConnectionTypes::find($this->value)->internalGuidSchemes ?? [] as $scheme) {
            if (str_starts_with($guid, strtolower($scheme) . '://')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Projects a `metadata.source_precedence` list, which also names non-media-server
     * sources such as `servarr` and `mediainfo`, onto the media-server order that picks the
     * unified winning row.
     *
     * Services the list does not rank are appended in catalog order rather than dropped,
     * because a precedence list saved before a service existed must still yield a
     * deterministic winner. An older saved list such as `["servarr","plex","mediainfo"]` then
     * resolves to plex, then jellyfin, then emby, the order the shipped default
     * `["servarr","nfo","plex","jellyfin","emby","mediainfo"]` names.
     *
     * @param list<string> $orderedSources highest precedence first
     * @return list<self>
     */
    public static function orderFromPrecedence(array $orderedSources): array
    {
        $ordered = [];
        foreach ($orderedSources as $source) {
            $service = self::tryFrom($source);
            if ($service !== null && !in_array($service, $ordered, true)) {
                $ordered[] = $service;
            }
        }
        foreach (self::cases() as $service) {
            if (!in_array($service, $ordered, true)) {
                $ordered[] = $service;
            }
        }

        return $ordered;
    }
}
