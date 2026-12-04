<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Idempotency;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The `Idempotency-Key` each v1 caller sent, in `runtime.api_idempotency_keys`.
 *
 * A request takes its key with an insert, so of two requests racing on one key exactly one
 * runs. A row is kept {@see SettingsRegistry::API_IDEMPOTENCY_KEPT_SECONDS}, and each claim
 * deletes the rows past that, so the table needs no sweep. The rows live in runtime.db,
 * because losing them loses a replay and no configuration.
 */
class IdempotencyStore
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Takes the key for this request, or reads the request that took it first.
     *
     * The answer is null when this request took the key and runs, and the earlier request's
     * record otherwise. A key whose first request never answered is taken over after
     * {@see SettingsRegistry::API_IDEMPOTENCY_PENDING_SECONDS}. An invalid-argument failure
     * says other requests freed and took the key twice during the claim.
     *
     * @return Result<IdempotencyRecord|null>
     */
    public function claim(string $caller, string $key, string $fingerprint, int $now): Result
    {
        $pruned = $this->runner->execute(
            'DELETE FROM "runtime"."api_idempotency_keys" WHERE created_at < :expired',
            [':expired' => [$now - SettingsRegistry::API_IDEMPOTENCY_KEPT_SECONDS, SQLITE3_INTEGER]],
            'idempotency prune',
            LogCategory::forClass(self::class),
        );
        if ($pruned->isFailure()) {
            return $pruned;
        }
        $abandoned = $this->runner->execute(
            'DELETE FROM "runtime"."api_idempotency_keys"
              WHERE caller = :caller AND idempotency_key = :key AND status IS NULL AND created_at < :abandoned',
            [
                ':caller'    => [$caller, SQLITE3_TEXT],
                ':key'       => [$key, SQLITE3_TEXT],
                ':abandoned' => [$now - SettingsRegistry::API_IDEMPOTENCY_PENDING_SECONDS, SQLITE3_INTEGER],
            ],
            'idempotency abandoned',
            LogCategory::forClass(self::class),
        );
        if ($abandoned->isFailure()) {
            return $abandoned;
        }

        // A refused first request frees its key between the insert and the read, so a key
        // found free again is taken once more rather than run without its row.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $inserted = $this->runner->execute(
                'INSERT OR IGNORE INTO "runtime"."api_idempotency_keys" (caller, idempotency_key, fingerprint, created_at)
                 VALUES (:caller, :key, :fingerprint, :now)',
                [
                    ':caller'      => [$caller, SQLITE3_TEXT],
                    ':key'         => [$key, SQLITE3_TEXT],
                    ':fingerprint' => [$fingerprint, SQLITE3_TEXT],
                    ':now'         => [$now, SQLITE3_INTEGER],
                ],
                'idempotency claim',
                LogCategory::forClass(self::class),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
            if ($inserted->getValue() === 1) {
                return Result::successWithNullableObject(null, IdempotencyRecord::class, 'Idempotency key taken.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }

            $row = $this->runner->fetchOne(
                'SELECT fingerprint, status, headers_json, body FROM "runtime"."api_idempotency_keys"
                  WHERE caller = :caller AND idempotency_key = :key',
                [':caller' => [$caller, SQLITE3_TEXT], ':key' => [$key, SQLITE3_TEXT]],
                'idempotency read',
                LogCategory::forClass(self::class),
            );
            if ($row->isFailure()) {
                return $row;
            }
            $found = $row->getValue();
            if ($found !== null) {
                return Result::successWithNullableObject(IdempotencyRecord::fromRow($found), IdempotencyRecord::class, 'Idempotency key read.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::invalidArgumentFailure('The Idempotency-Key was freed and taken again while this request read it.', LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores the answer of the request that took the key.
     *
     * @param array<string, string> $headers
     * @return Result<int>
     */
    public function answer(string $caller, string $key, int $status, array $headers, string $body): Result
    {
        return $this->runner->execute(
            'UPDATE "runtime"."api_idempotency_keys" SET status = :status, headers_json = :headers, body = :body
              WHERE caller = :caller AND idempotency_key = :key AND status IS NULL',
            [
                ':status'  => [$status, SQLITE3_INTEGER],
                ':headers' => [(string) Json::encodeValue($headers), SQLITE3_TEXT],
                ':body'    => [$body, SQLITE3_TEXT],
                ':caller'  => [$caller, SQLITE3_TEXT],
                ':key'     => [$key, SQLITE3_TEXT],
            ],
            'idempotency answer',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Frees a key whose request was refused, so the caller can send it again once fixed.
     *
     * @return Result<int>
     */
    public function release(string $caller, string $key): Result
    {
        return $this->runner->execute(
            'DELETE FROM "runtime"."api_idempotency_keys" WHERE caller = :caller AND idempotency_key = :key AND status IS NULL',
            [':caller' => [$caller, SQLITE3_TEXT], ':key' => [$key, SQLITE3_TEXT]],
            'idempotency release',
            LogCategory::forClass(self::class),
        );
    }
}
