<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * v158 to v159: `tasks:launch`, `tasks:cancel` and `tasks:retry` merge into `tasks:run`, so a
 * stored token keeps what it could do under the v1 scope set. Every other scope stays, in its
 * stored order, and a scope listed twice after the merge is kept once. See
 * docs/API.md "Scopes".
 */
final class V159ApiTokenScopes implements MigrationStep
{
    /** @var array<string, string> */
    private const array MERGED = [
        'tasks:launch' => 'tasks:run',
        'tasks:cancel' => 'tasks:run',
        'tasks:retry'  => 'tasks:run',
    ];

    public function targetVersion(): int
    {
        return 159;
    }

    public function describe(): string
    {
        return 'Merging the launch, cancel, and retry token scopes into tasks:run';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $handler = new ResultHandler($logger);
        $rewritten = $this->rewrite(new SqliteStatementRunner($db, $logger), $handler)->log($handler, __METHOD__);
        if ($rewritten->isFailure()) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not merge the token scopes: ' . $rewritten->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        $logger->info(sprintf('Merged the task scopes of %s into tasks:run.', CountFormatter::withNoun((int) $rewritten->getValue(), 'API token', 'API tokens')), LogCategory::forClass(self::class));

        return Result::success('API tokens hold the v1 scopes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites every token whose scopes change, and returns how many changed.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, ResultHandler $handler): Result
    {
        $rows = $runner->fetchAll('SELECT id, scopes FROM api_tokens ORDER BY id', [], __METHOD__)->log($handler, __METHOD__);
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $changed = 0;
        foreach ($rows->getValue() as $row) {
            $stored = RowCast::string($row['scopes']);
            $merged = self::merge($stored);
            if ($merged === $stored) {
                continue;
            }
            $written = $runner->execute(
                'UPDATE api_tokens SET scopes = :scopes, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':scopes' => [$merged, SQLITE3_TEXT], ':id' => [RowCast::int($row['id']), SQLITE3_INTEGER]],
                __METHOD__,
            )->log($handler, __METHOD__);
            if ($written->isFailure()) {
                return Result::databaseFailure($written->getMessage());
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Merged the token scopes.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Maps each stored scope through {@see MERGED} and keeps the first of any repeat. */
    private static function merge(string $stored): string
    {
        $scopes = [];
        foreach (explode(',', $stored) as $scope) {
            $scope = trim($scope);
            if ($scope === '') {
                continue;
            }
            $scope = self::MERGED[$scope] ?? $scope;
            if (!in_array($scope, $scopes, true)) {
                $scopes[] = $scope;
            }
        }

        return implode(',', $scopes);
    }
}
