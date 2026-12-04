<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\ScriptTaskApi;

/**
 * The role a connection plays, decided by its `connections.type`.
 *
 * Code that needs the media managers, the subtitle managers, the media servers, the processing
 * types or the metadata providers reads {@see types()} rather than spelling the types out. A
 * person reads the processing role as Encoder, which {@see label()} says. A subtitle manager,
 * such as Bazarr, downloads subtitles for the titles of the media managers it follows. Each type's descriptor in
 * {@see ConnectionTypes} names its role. The satellite writers validate `service` against
 * these lists rather than a schema CHECK, so a new type needs no table rebuild. The cases are in
 * the order a person reads the kinds in Add Connection and Setup.
 */
#[ScriptTaskApi('A task names the connections it works through.')]
enum ConnectionRole
{
    case MediaManager;
    case MediaServer;
    case MetadataProvider;
    case SubtitleManager;
    case Processing;

    /** The role of a connection type, or null for a type the app does not know. */
    public static function forType(string $type): ?self
    {
        return ConnectionTypes::find($type)?->role;
    }

    /**
     * Every connection type the app accepts, in role order: media managers, subtitle managers,
     * processing, media servers, then metadata providers.
     *
     * @return list<string>
     */
    public static function allTypes(): array
    {
        return [
            ...self::MediaManager->types(),
            ...self::SubtitleManager->types(),
            ...self::Processing->types(),
            ...self::MediaServer->types(),
            ...self::MetadataProvider->types(),
        ];
    }

    /** The role's name as a person reads it, in sentence case, such as "Media manager". */
    public function label(): string
    {
        return match ($this) {
            self::MediaManager => 'Media manager',
            self::SubtitleManager => 'Subtitle manager',
            self::MediaServer => 'Media server',
            self::Processing => 'Encoder',
            self::MetadataProvider => 'Metadata provider',
        };
    }

    /** The plural of {@see label()}, such as "Media managers". */
    public function pluralLabel(): string
    {
        return $this->label() . 's';
    }

    /**
     * This role's types as comma-separated SQL string literals, for an `IN (...)`.
     *
     * A satellite writer takes `service` from `connections.type` only when this list holds
     * it, so a connection of another role yields NULL and the NOT NULL `service` refuses the
     * row. The values come from {@see types()} rather than from input.
     */
    public function sqlLiteral(): string
    {
        return implode(',', array_map(static fn(string $type): string => "'" . $type . "'", $this->types()));
    }

    /**
     * The connection types that play this role, in the order the connection dialog lists
     * them.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return ConnectionTypes::typesOf($this);
    }
}
