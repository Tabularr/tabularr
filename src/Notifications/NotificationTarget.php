<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One `notification_targets` row: where the app sends the events a target subscribes to.
 *
 * `$secrets` holds the address, headers, tokens and signing secret, which are stored secrets
 * and never reach a page or a log. A Script target reads server paths, because it runs on the
 * server, and every other kind reads the caller's view through `$pathMappings`.
 */
final readonly class NotificationTarget
{
    /** The kind that runs a file from the data folder's scripts on the server. */
    public const string SCRIPT_KIND = 'script';

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $secrets
     * @param list<array{remote: string, local: string}> $pathMappings
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $kind,
        public bool $isEnabled,
        public array $settings,
        #[\SensitiveParameter]
        public array $secrets,
        public array $pathMappings,
        public ?string $scriptName,
        public ?string $scriptSha256,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            name: RowCast::string($row['name'] ?? null),
            kind: RowCast::string($row['kind'] ?? null),
            isEnabled: RowCast::int($row['is_enabled'] ?? null) === 1,
            settings: Json::decodeObjectOrEmpty(RowCast::string($row['settings_json'] ?? null)),
            secrets: Json::decodeObjectOrEmpty(RowCast::string($row['secrets_json'] ?? null)),
            pathMappings: self::decodePathMappings(RowCast::string($row['path_mappings_json'] ?? null)),
            scriptName: RowCast::nullableString($row['script_name'] ?? null),
            scriptSha256: RowCast::nullableString($row['script_sha256'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
        );
    }

    /**
     * Whether this is a Script target the sender switched off because its file changed. A
     * user's switch clears the fingerprint, so only the sender leaves one on a target that is
     * off.
     */
    public function isOffForChangedScript(): bool
    {
        return $this->kind === self::SCRIPT_KIND && !$this->isEnabled && $this->scriptSha256 !== null;
    }

    /** The paths this target's deliveries carry. */
    public function pathDialect(): NotificationPathDialect
    {
        return $this->kind === self::SCRIPT_KIND
            ? NotificationPathDialect::server()
            : NotificationPathDialect::caller($this->pathMappings);
    }

    /**
     * The stored rules, dropping an entry without both halves. A column that is not a list
     * reads as no rules, as a token's does.
     *
     * @return list<array{remote: string, local: string}>
     */
    private static function decodePathMappings(string $json): array
    {
        $rules = [];
        foreach (Json::decodeArrayOrEmpty($json) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $remote = is_string($entry['remote'] ?? null) ? trim($entry['remote']) : '';
            $local = is_string($entry['local'] ?? null) ? trim($entry['local']) : '';
            if ($remote !== '' && $local !== '') {
                $rules[] = ['remote' => $remote, 'local' => $local];
            }
        }

        return $rules;
    }
}
