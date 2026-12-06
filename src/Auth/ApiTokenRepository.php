<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Persistence for external-API bearer tokens (the api_tokens table).
 *
 * The token is stored in plaintext and is the authentication lookup key.
 * {@see findByToken()} reads the UNIQUE index on that column. Tokens follow the Sonarr
 * and Radarr model, re-displayable and copyable from the UI, so a hash sitting beside the
 * plaintext would protect nothing.
 */
class ApiTokenRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * Token ids already reported as carrying an undecodable path_mappings value, so the
     * warning is one line per token per process rather than one per request.
     *
     * @var array<int, true>
     */
    private array $warnedMalformedMappings = [];

    public function __construct(
        MainDatabase     $mainDatabase,
        private readonly LoggerInterface     $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger);
    }

    /**
     * Insert a new token row.
     *
     * `$pathMappings` is the caller's own path dialect, stored as a JSON list so the rows
     * travel as one value. They have no identity of their own and are read only as a
     * complete set for one token. An empty list stores `''`, which is the value an
     * unmapped row holds, so a missing dialect has one spelling.
     *
     * `$expiresAt` is the moment the token stops being accepted, and null is never.
     *
     * @param list<string> $scopes
     * @param list<array{remote: string, local: string}> $pathMappings
     * @return Result<int> The new token id.
     */
    public function create(
        string $label,
        #[\SensitiveParameter]
        string $token,
        array $scopes,
        array $pathMappings = [],
        ?string $expiresAt = null,
    ): Result {
        $encodedMappings = $pathMappings === [] ? '' : Json::encodeValue(array_values($pathMappings));
        if ($encodedMappings === null) {
            return Result::invalidJsonFailure('Could not encode API token path mappings for storage.');
        }

        $result = $this->sqliteStatementRunner->execute(
            'INSERT INTO api_tokens (label, token, scopes, path_mappings_json, expires_at, created_at, updated_at)
             VALUES (:label, :token, :scopes, :path_mappings, :expires_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
            [
                ':label'  => [$label, SQLITE3_TEXT],
                ':token'  => [$token, SQLITE3_TEXT],
                ':scopes' => [implode(',', $scopes), SQLITE3_TEXT],
                ':path_mappings' => [$encodedMappings, SQLITE3_TEXT],
                ':expires_at' => [$expiresAt, $expiresAt === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'create',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt(
            (int) $this->db->lastInsertRowID(),
            'Token created.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<list<ApiToken>>
     */
    public function listAll(): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, label, token, scopes, path_mappings_json, revoked_at, expires_at, last_used_at, created_at, updated_at
               FROM api_tokens
              ORDER BY created_at DESC, id DESC',
            [],
            'listAll',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $tokens = [];
        foreach ($result->getValue() as $row) {
            $tokens[] = $this->hydrate($row);
        }

        return Result::successWithArray($tokens, 'Tokens loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Look up a single token by its row id.
     *
     * The Security page identifies a token by id rather than by its plaintext, because the page
     * no longer holds the plaintext. See docs/SECURITY.md "Stored secrets are absent until an
     * explicit reveal".
     *
     * @return Result<ApiToken|null> Null means "no such token".
     */
    public function findById(int $id): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, label, token, scopes, path_mappings_json, revoked_at, expires_at, last_used_at, created_at, updated_at
               FROM api_tokens
              WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'findById',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            /** @var Result<ApiToken|null> */
            return Result::success('No matching token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<ApiToken|null> */
        return Result::successWithObject($this->hydrate($row), 'Token resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Look up a single token by its plaintext value (indexed, UNIQUE).
     *
     * @return Result<ApiToken|null> Null means "no such token".
     */
    public function findByToken(#[\SensitiveParameter] string $token): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, label, token, scopes, path_mappings_json, revoked_at, expires_at, last_used_at, created_at, updated_at
               FROM api_tokens
              WHERE token = :token',
            [':token' => [$token, SQLITE3_TEXT]],
            'findByToken',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            /** @var Result<ApiToken|null> */
            return Result::success('No matching token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<ApiToken|null> */
        return Result::successWithObject($this->hydrate($row), 'Token resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks a token revoked. It is idempotent, because revoking an already-revoked token
     * is a no-op at the SQL level that refreshes the timestamp.
     *
     * @return Result<int> Rows affected.
     */
    public function revoke(int $id): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE api_tokens SET revoked_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'revoke',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Best-effort "last seen" stamp, called after a successful authentication.
     *
     * @return Result<int> Rows affected.
     */
    public function touchLastUsed(int $id): Result
    {
        return $this->sqliteStatementRunner->execute(
            'UPDATE api_tokens SET last_used_at = CURRENT_TIMESTAMP WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'touchLastUsed',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Build the model, and say so when a stored path mapping did not survive decoding.
     *
     * {@see ApiToken::decodePathMappings()} degrades a malformed column to no rules rather
     * than failing the request, because a caller must not go offline over a stored row it
     * can neither see nor fix. Silence is the wrong other half of that bargain. Translating
     * nothing looks identical to translating correctly until the task runs against a path
     * the server cannot see, and an unmatched path is invisible rather than an error. The
     * log line is the one place that mismatch surfaces.
     *
     * It is deduplicated per instance, because findByToken() runs on every API request and
     * this object outlives the request under worker mode. That gives one line per token per
     * process rather than one per call.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ApiToken
    {
        $token = ApiToken::fromRow($row);

        $stored = trim(is_string($row['path_mappings_json'] ?? null) ? $row['path_mappings_json'] : '');
        if ($stored !== '' && $token->pathMappings === [] && !isset($this->warnedMalformedMappings[$token->id])) {
            $this->warnedMalformedMappings[$token->id] = true;
            $this->logger->warning(
                'Token "' . LogText::name($token->label) . '" (id ' . $token->id . ') has a stored '
                . 'path_mappings_json value that decoded to no usable rules; its paths are being passed through '
                . 'untranslated. Recreate the token to set them again.',
                LogCategory::forClass(self::class),
            );
        }

        return $token;
    }
}
