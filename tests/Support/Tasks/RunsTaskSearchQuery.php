<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\BuiltQuery;
use App\Library\Files\SearchQueryValidator;

/** Runs a task's discovery query on an in-memory database, through the validator a run applies. */
trait RunsTaskSearchQuery
{
    /**
     * The paths `$query` selects from a database `$fixture` builds.
     *
     * @return list<string>
     */
    private static function searchQueryPaths(?BuiltQuery $query, string $fixture): array
    {
        if ($query === null) {
            self::fail('Discovery returns no query.');
        }
        self::assertTrue(SearchQueryValidator::validate($query->sql)->isSuccess(), 'The search query validator refuses the query.');
        $db = new \SQLite3(':memory:');
        try {
            $db->exec($fixture);
            $stmt = $db->prepare($query->sql);
            if ($stmt === false) {
                \Tests\Support\FileTransferFactory::silentLogger()->error($db->lastErrorMsg());
                self::fail($db->lastErrorMsg());
            }
            foreach ($query->bindings as $key => [$value, $type]) {
                $stmt->bindValue($key, $value, $type);
            }
            $rows = $stmt->execute();
            if ($rows === false) {
                self::fail($db->lastErrorMsg());
            }
            $paths = [];
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
                $path = $row['file_path'] ?? null;
                self::assertIsString($path);
                $paths[] = $path;
            }

            return $paths;
        } finally {
            $db->close();
        }
    }
}
