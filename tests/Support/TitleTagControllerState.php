<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Web\Http\Response;
use Dom\HTMLDocument;
use Dom\XPath;

/** Captures controller errors and database rows for refusal assertions. */
trait TitleTagControllerState
{
    /**
     * The complete text of each error shown in the response.
     *
     * A callout joins some words with a no-break space, which reads here as a space.
     *
     * @return list<string>
     */
    private function responseErrors(Response $response): array
    {
        if (str_contains($response->getHeaders()['Content-Type'] ?? '', 'application/json')) {
            $body = Json::decodeArrayOrEmpty($response->getBody());

            return [RowCast::string($body['error'] ?? null)];
        }
        $document = HTMLDocument::createFromString($response->getBody(), LIBXML_NOERROR, 'UTF-8');
        $xpath = new XPath($document);
        $errors = [];
        foreach ($xpath->query('//*[@role="alert" or contains(concat(" ", @class, " "), " callout--danger ") or contains(concat(" ", @class, " "), " inline-status--error ") or contains(concat(" ", @class, " "), " empty-state--error ")]') as $node) {
            $errors[] = trim(str_replace("\u{00A0}", ' ', $node->textContent ?? ''));
        }

        return $errors;
    }

    /** @return array<string, list<array<string, mixed>>> Rows from every application table, including empty tables. */
    private function databaseRows(SqliteConnection $db): array
    {
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertNotFalse($tables);
        $snapshot = [];
        while (($table = $tables->fetchArray(SQLITE3_ASSOC)) !== false) {
            $name = RowCast::string($table['name']);
            $rows = $db->query('SELECT * FROM "' . str_replace('"', '""', $name) . '"');
            self::assertNotFalse($rows);
            $snapshot[$name] = [];
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
                $snapshot[$name][] = $row;
            }
            $rows->finalize();
        }
        $tables->finalize();
        self::assertNotSame([], $snapshot);

        return $snapshot;
    }
}
