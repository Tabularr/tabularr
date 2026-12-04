<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use JsonSerializable;

/**
 * Typed model for a row in the api_tokens table.
 *
 * A bearer token for the external HTTP API. The full {@see $token} is stored in
 * plaintext so it can be re-shown and copied in the UI, as Sonarr, Radarr and Plex store
 * their API keys, and it is the indexed lookup key used during authentication. It leaves
 * the server one at a time and only when asked for, through
 * `POST /ui/settings/api-tokens/{id}/reveal`, and never through {@see jsonSerialize()}.
 * {@see displayPrefix()} derives the non-secret leading fragment for list display rather
 * than storing it a second time. {@see $scopes} is the set of capability strings the
 * token may exercise, listed in ApiTokenService::SCOPES.
 *
 * {@see $pathMappings} is the caller's own path dialect: ordered `{remote, local}` prefix
 * rules applied to the paths this token sends, before the install-wide Path Translation
 * table. The dialect belongs to the speaker, and the token identifies the speaker.
 *
 * {@see $expiresAt} is the moment the token stops being accepted, and null is never, which
 * is what every token minted before the column existed holds. Expiry and revocation are
 * separate facts: one is a decision made at mint time and the other a decision made since,
 * and a token can be both.
 */
final readonly class ApiToken implements JsonSerializable
{
    /**
     * @param list<string> $scopes
     * @param list<array{remote: string, local: string}> $pathMappings
     */
    public function __construct(
        public int     $id,
        public string  $label,
        #[\SensitiveParameter]
        public string  $token,
        public array   $scopes,
        public ?string $revokedAt,
        public ?string $lastUsedAt,
        public string  $createdAt,
        public string  $updatedAt,
        public array   $pathMappings = [],
        public ?string $expiresAt = null,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id         : RowCast::int($row['id'] ?? null),
            label      : RowCast::string($row['label'] ?? null),
            token      : RowCast::string($row['token'] ?? null),
            scopes     : self::decodeScopes(RowCast::string($row['scopes'] ?? null)),
            revokedAt  : RowCast::nullableString($row['revoked_at'] ?? null),
            lastUsedAt : RowCast::nullableString($row['last_used_at'] ?? null),
            createdAt  : RowCast::string($row['created_at'] ?? null),
            updatedAt  : RowCast::string($row['updated_at'] ?? null),
            pathMappings: self::decodePathMappings(RowCast::string($row['path_mappings_json'] ?? null)),
            expiresAt  : RowCast::nullableString($row['expires_at'] ?? null),
        );
    }

    /**
     * The non-secret leading fragment that identifies a token in a list without
     * revealing it. It is derived rather than stored, because a persisted copy could only
     * disagree with the token it describes.
     */
    public function displayPrefix(): string
    {
        return substr($this->token, 0, ApiTokenService::DISPLAY_PREFIX_LENGTH);
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    /**
     * Whether the token's expiry date has passed.
     *
     * A token with no date never expires. An unparseable one is read as expired: the
     * column is written by this app alone and from one enum, so a value that cannot be
     * read is a corrupted row, and the safe reading of a corrupted credential is that it
     * is not usable.
     */
    public function isExpired(): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $expiresAt = DbClock::parse($this->expiresAt);

        return $expiresAt === null || $expiresAt <= time();
    }

    /** Whether the token still authenticates: neither revoked nor past its date. */
    public function isUsable(): bool
    {
        return !$this->isRevoked() && !$this->isExpired();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * Whether this token exists for the app's own plumbing rather than for a caller.
     *
     * It lives on the model rather than on the service, because every consumer is a list
     * being filtered for display and none of them needs a service to ask a question the
     * row answers. Any internal scope makes the token internal. A token is one or the
     * other and never a mixture, because {@see \App\Auth\ApiTokenService} keeps
     * the two vocabularies apart at mint time.
     */
    public function isInternal(): bool
    {
        foreach (ApiTokenService::INTERNAL_SCOPES as $scope) {
            if ($this->hasScope($scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Serializes to a frontend JSON shape, carrying the identifying prefix and never the
     * token.
     *
     * The token is still re-displayable, and one at a time, through
     * `POST /ui/settings/api-tokens/{id}/reveal`. A list that carried every plaintext put the
     * whole set in reach of anything that could make one request, which is what the page is
     * being asked for a token at a time to avoid. See docs/SECURITY.md "Stored secrets are
     * absent until an explicit reveal".
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id'           => $this->id,
            'label'        => $this->label,
            'token_prefix' => $this->displayPrefix(),
            'scopes'       => $this->scopes,
            'revoked'      => $this->isRevoked(),
            'revoked_at'   => $this->revokedAt,
            'expired'      => $this->isExpired(),
            'expires_at'   => $this->expiresAt,
            'last_used_at' => $this->lastUsedAt,
            'created_at'   => $this->createdAt,
            'path_mappings' => $this->pathMappings,
        ];
    }

    /**
     * Decode the JSON `path_mappings` column into validated `{remote, local}` rows.
     *
     * A malformed column degrades to "this caller has no dialect of its own" rather than
     * failing the request. A row missing either half is dropped, because a half-rule
     * translates nothing and {@see \App\Config\Model\PathMapper} would drop it
     * too.
     *
     * @return list<array{remote: string, local: string}>
     */
    private static function decodePathMappings(string $json): array
    {
        $trimmed = trim($json);
        if ($trimmed === '') {
            return [];
        }

        // ApiTokenRepository::hydrate() reports a column that decodes to no rules, once per
        // token per process, so a lookup on every request does not log it again here.
        $decoded = Json::decodeValue($trimmed, $jsonError);
        if (!is_array($decoded)) {
            return [];
        }

        $rules = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $remote = is_string($entry['remote'] ?? null) ? trim($entry['remote']) : '';
            $local = is_string($entry['local'] ?? null) ? trim($entry['local']) : '';
            if ($remote === '' || $local === '') {
                continue;
            }
            $rules[] = ['remote' => $remote, 'local' => $local];
        }

        return $rules;
    }

    /**
     * Decode the comma-separated scopes column into a clean list.
     *
     * @return list<string>
     */
    private static function decodeScopes(string $csv): array
    {
        $trimmed = trim($csv);
        if ($trimmed === '') {
            return [];
        }

        $parts = array_map('trim', explode(',', $trimmed));
        return array_values(array_filter($parts, static fn(string $s): bool => $s !== ''));
    }
}
