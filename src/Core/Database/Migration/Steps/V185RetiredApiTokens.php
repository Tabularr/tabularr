<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * v184 to v185: every API token that does not start with `tbr_` is deleted.
 *
 * Tokens made under the app's earlier name carry its prefix, and they are retired rather
 * than keep two prefixes alive. A trigger that used one keeps its row and needs a new
 * token, which its row on Settings → Triggers asks for. The app's own internal token is
 * minted again on its next use.
 */
final class V185RetiredApiTokens implements MigrationStep
{
    /** The prefix every token minted since this step carries, as `ApiTokenService` mints it. */
    private const string CURRENT_PREFIX = 'tbr_';

    public function targetVersion(): int
    {
        return 185;
    }

    public function describe(): string
    {
        return 'Deleting the API tokens made under the earlier prefix';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // The trigger rows let go of the token first, which the foreign key's ON DELETE SET
        // NULL does too, so the step does not depend on the connection enforcing it.
        $retired = 'SELECT id FROM api_tokens WHERE substr(token, 1, ' . strlen(self::CURRENT_PREFIX) . ') <> :prefix';
        foreach ([
            'UPDATE triggers SET token_id = NULL WHERE token_id IN (' . $retired . ')',
            'DELETE FROM api_tokens WHERE id IN (' . $retired . ')',
        ] as $sql) {
            $statement = $db->prepare($sql);
            if ($statement === false) {
                return Result::databaseFailure('Failed preparing the retired token cleanup: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $statement->bindValue(':prefix', self::CURRENT_PREFIX, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                return Result::databaseFailure('Failed deleting the retired API tokens: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $removed = $db->changes();
        if ($removed > 0) {
            $logger->notice('Deleted ' . CountFormatter::withNoun($removed, 'API token', 'API tokens') . ' made before tbr_. Make a new token for each app that used one.', LogCategory::forClass(self::class));
        }

        return Result::success('Retired API tokens deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
