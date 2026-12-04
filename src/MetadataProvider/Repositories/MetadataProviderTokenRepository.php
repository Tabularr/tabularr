<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * `runtime.metadataprovider_tokens`, the login token a metadata provider issued for one key.
 *
 * A provider that logs in, such as TheTVDB, keeps its token here, so each process reuses it
 * until it nears its expiry rather than logging in again. A row is keyed by the provider type
 * and a hash of the key, so a changed key never reuses the old key's token. A row names no
 * connection, so {@see \App\MetadataProvider\MetadataProviderDataPurge} deletes every token of
 * the provider a cleared or deleted connection asked, and the next request logs in again.
 */
class MetadataProviderTokenRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The stored token for a provider and key hash, or '' when none is stored or it is about to
     * expire.
     *
     * @return Result<string>
     */
    public function find(string $service, string $keyHash): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT token FROM "runtime"."metadataprovider_tokens"
              WHERE service = :service AND key_hash = :key_hash AND expires_at > :fresh_until',
            [
                ':service'     => [$service, SQLITE3_TEXT],
                ':key_hash'    => [$keyHash, SQLITE3_TEXT],
                ':fresh_until' => [DbClock::fromTimestamp(time() + SettingsRegistry::METADATA_PROVIDER_TOKEN_EXPIRY_MARGIN_SECONDS), SQLITE3_TEXT],
            ],
            'find metadata provider token',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        return Result::successWithString(RowCast::string($row->getValue()['token'] ?? null), '', LogLevel::Debug);
    }

    /**
     * Stores the token a login issued, replacing the key's earlier one, and deletes every token
     * that has expired, because no login replaces the token of a key a connection no longer holds.
     *
     * @return Result<null>
     */
    public function save(string $service, string $keyHash, #[\SensitiveParameter] string $token, int $expiresAt): Result
    {
        $saved = $this->runner->execute(
            'INSERT INTO "runtime"."metadataprovider_tokens" (service, key_hash, token, issued_at, expires_at)
             VALUES (:service, :key_hash, :token, :issued_at, :expires_at)
             ON CONFLICT(service, key_hash) DO UPDATE SET
                token = excluded.token, issued_at = excluded.issued_at, expires_at = excluded.expires_at',
            [
                ':service'    => [$service, SQLITE3_TEXT],
                ':key_hash'   => [$keyHash, SQLITE3_TEXT],
                ':token'      => [$token, SQLITE3_TEXT],
                ':issued_at'  => [DbClock::now(), SQLITE3_TEXT],
                ':expires_at' => [DbClock::fromTimestamp($expiresAt), SQLITE3_TEXT],
            ],
            'save metadata provider token',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }
        $expired = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_tokens" WHERE expires_at <= :now',
            [':now' => [DbClock::now(), SQLITE3_TEXT]],
            'delete expired metadata provider tokens',
            LogCategory::forClass(self::class),
        );
        if ($expired->isFailure()) {
            return $expired;
        }

        /** @var Result<null> */
        return Result::success('Metadata provider token saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops a key's token, after the provider refused it.
     *
     * @return Result<null>
     */
    public function forget(string $service, string $keyHash): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."metadataprovider_tokens" WHERE service = :service AND key_hash = :key_hash',
            [':service' => [$service, SQLITE3_TEXT], ':key_hash' => [$keyHash, SQLITE3_TEXT]],
            'forget metadata provider token',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        /** @var Result<null> */
        return Result::success('Metadata provider token forgotten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
