<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * SQL owner for `runtime.notification_seen_health_issues`, the health issues the detector
 * last saw, each with the fingerprint it saw. An issue that names several things has a row for
 * each of them too, {@see partKey()}, with the occurrence an alert named.
 *
 * Losing runtime.db empties it, and the detector then announces each current issue once more.
 */
class NotificationSeenHealthIssueRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger);
    }

    /**
     * The fingerprint last seen for each issue key.
     *
     * @return Result<array<string, string>>
     */
    public function seen(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT issue_key, fingerprint FROM "runtime"."notification_seen_health_issues"',
            [],
            'seen',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $seen = [];
        foreach ($rows->getValue() as $row) {
            $seen[RowCast::string($row['issue_key'] ?? null)] = RowCast::string($row['fingerprint'] ?? null);
        }

        /** @var Result<array<string, string>> $result */
        $result = Result::successWithArray($seen, 'Seen health issues read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /** The key of the row of one of the things an issue names. */
    public static function partKey(string $issueKey, string $part): string
    {
        return self::partPrefix($issueKey) . $part;
    }

    /** What the keys of every part of an issue start with. No issue's own key holds the mark. */
    public static function partPrefix(string $issueKey): string
    {
        return $issueKey . '#';
    }

    /**
     * When the seen set was last replaced with the issue in it, or '' when it holds none.
     *
     * @return Result<string>
     */
    public function seenAt(string $issueKey): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT seen_at FROM "runtime"."notification_seen_health_issues" WHERE issue_key = :issue_key',
            [':issue_key' => [$issueKey, SQLITE3_TEXT]],
            'seen at',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithString(RowCast::string($row->getValue()['seen_at'] ?? null), 'Seen time read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Replaces the seen set with the issues present now, so an issue that clears and returns
     * is announced again.
     *
     * @param array<string, string> $fingerprints issue key => fingerprint
     * @return Result<null>
     */
    public function replace(array $fingerprints): Result
    {
        $error = '';
        $replaced = $this->transactions->runImmediateOnKey('runtime', 'notification_seen_health_issues', 'issue_key', function () use ($fingerprints, &$error): bool {
            $cleared = $this->runner->execute(
                'DELETE FROM "runtime"."notification_seen_health_issues"',
                [],
                'replace clear',
                LogCategory::forClass(self::class),
            );
            if ($cleared->isFailure()) {
                $error = $cleared->getMessage();
                return false;
            }
            $now = DbClock::now();
            foreach ($fingerprints as $key => $fingerprint) {
                $inserted = $this->runner->execute(
                    'INSERT INTO "runtime"."notification_seen_health_issues" (issue_key, fingerprint, seen_at)
                     VALUES (:issue_key, :fingerprint, :seen_at)',
                    [
                        ':issue_key'   => [$key, SQLITE3_TEXT],
                        ':fingerprint' => [$fingerprint, SQLITE3_TEXT],
                        ':seen_at'     => [$now, SQLITE3_TEXT],
                    ],
                    'replace insert',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    $error = $inserted->getMessage();
                    return false;
                }
            }

            return true;
        }, 'NotificationSeenHealthIssueRepository replace');
        if ($replaced !== true) {
            return Result::databaseFailure('Could not record the health issues seen: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Recorded ' . count($fingerprints) . ' seen health issues.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
