<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\RowCast;
use App\Tasks\Naming\GeneratedName;
use JsonSerializable;

/**
 * Typed model for a row in the `triggers` table, with its ordered preset ids.
 *
 * A trigger starts its task when its app calls `/hooks/triggers/{uid}` with its own token.
 * `uid` survives a settings import, and `retiredHookPath` is the path a person still has to
 * replace in the calling app, or null.
 * `source` is a media manager webhook type, {@see SOURCE_BAZARR} or {@see SOURCE_SCRIPT}.
 * `tokenId` is null until a token is chosen, which is how a trigger imported from a
 * settings bundle arrives. `connectionKey` is the id of the connection Setup made the trigger
 * for, which a rename of either leaves as it is, and null for any other trigger. `offReason` is
 * the sentence the row shows while it stays off because Tabularr turned it off, and turning the
 * trigger on clears it.
 */
final readonly class Trigger implements JsonSerializable
{
    /** Bazarr's external webhook, a GET carrying the media folder in `?path=`. */
    public const string SOURCE_BAZARR = 'bazarr';

    /** A script or another app, a POST carrying `targetPaths`. */
    public const string SOURCE_SCRIPT = 'script';

    /** What the trigger wizard calls a script source a webhook from another app calls. */
    public const string CUSTOM_WEBHOOK_LABEL = 'Custom Webhook';

    /** What the trigger wizard calls a script source a command on this computer calls. */
    public const string CUSTOM_COMMAND_LABEL = 'Custom Command';

    /** @param list<int> $presetIds */
    public function __construct(
        public int     $id,
        public string  $name,
        public string  $source,
        public string  $taskKey,
        public ?int    $tokenId,
        public bool    $isEnabled,
        public array   $presetIds,
        public string  $createdAt,
        public string  $updatedAt,
        public ?string $connectionKey = null,
        public string  $uid = '',
        public ?string $retiredHookPath = null,
        public ?string $offReason = null,
        /** The name the trigger wizard offered, which follows the task's label, or null for a name a person gave. */
        public ?GeneratedName $generatedName = null,
        /**
         * The version of the task options the trigger was saved in, which a run of a trigger with
         * no preset reads a default it kept from, or null for a query that does not read it. See
         * {@see \App\Tasks\Execution\TaskOptionHistory}.
         */
        public ?int $optionsVersion = null,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @param list<int> $presetIds the trigger's presets in position order
     */
    public static function fromRow(array $row, array $presetIds): self
    {
        return new self(
            id       : RowCast::int($row['id'] ?? null),
            name     : RowCast::string($row['name'] ?? null),
            source   : RowCast::string($row['source'] ?? null),
            taskKey  : RowCast::string($row['task_key'] ?? null),
            tokenId  : RowCast::nullableInt($row['token_id'] ?? null),
            isEnabled: RowCast::bool($row['is_enabled'] ?? null),
            presetIds: $presetIds,
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
            connectionKey: RowCast::nullableString($row['connection_config_key'] ?? null),
            uid: RowCast::string($row['uid'] ?? null),
            retiredHookPath: RowCast::nullableString($row['retired_hook_path'] ?? null),
            offReason: RowCast::nullableString($row['off_reason'] ?? null),
            generatedName: GeneratedName::fromStored($row['name_kind'] ?? null, $row['name_prefix'] ?? null, $row['name_suffix'] ?? null),
            optionsVersion: array_key_exists('options_version', $row) ? RowCast::int($row['options_version']) : null,
        );
    }

    /** The HTTP method the source's app sends: GET for Bazarr, POST for every other. */
    public function httpMethod(): string
    {
        return self::methodOf($this->source);
    }

    /** The HTTP method a source's app sends. */
    public static function methodOf(string $source): string
    {
        return $source === self::SOURCE_BAZARR ? 'GET' : 'POST';
    }

    /**
     * The name of a source, which the Triggers list shows and which begins the name the trigger
     * wizard gives a trigger. A media manager and Bazarr are named by their connection type, and
     * a script by the word Script.
     */
    public static function sourceLabel(string $source): string
    {
        return $source === self::SOURCE_SCRIPT ? 'Script' : ConnectionTypeCatalog::label($source);
    }

    /**
     * The names the trigger wizard gives a source, which begin the name it offers a trigger. A
     * script source is a Custom Webhook or a Custom Command there.
     *
     * @return list<string>
     */
    public static function offeredSourceLabels(string $source): array
    {
        return $source === self::SOURCE_SCRIPT ? [self::CUSTOM_WEBHOOK_LABEL, self::CUSTOM_COMMAND_LABEL] : [self::sourceLabel($source)];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id'         => $this->id,
            'uid'        => $this->uid,
            'name'       => $this->name,
            'source'     => $this->source,
            'task_key'   => $this->taskKey,
            'token_id'   => $this->tokenId,
            'is_enabled' => $this->isEnabled,
            'preset_ids' => $this->presetIds,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
