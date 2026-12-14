<?php

declare(strict_types=1);

namespace Tests\Integration\Library\TitleHistory;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleEventAction;
use App\Library\TitleHistory\TitleHistory;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Library/TitleHistory/TitleHistory.php
 *
 * The triggers of the Title History write a row for every change to a title they watch, with
 * the numbers of `TitleEventAction`, and write none for a change a source makes again on every
 * read. `TitleHistory::record()` names the cause on the rows a write made. See
 * docs/MEDIA_IDENTITY.md "Title History".
 */
final class TitleHistoryTriggersTest extends LibraryMutationDatabaseTest
{
    /** Every action has a trigger that writes it, and every trigger writes an action there is. */
    public function testTheTriggersWriteTheActionsTheEnumNames(): void
    {
        $written = [];
        foreach (CurrentSchema::titleHistoryStatements() as $sql) {
            if (preg_match_all('/VALUES \([^,]+, CAST\(strftime\(\'%s\', \'now\'\) AS INTEGER\), (\d+),/', $sql, $matches) > 0) {
                foreach ($matches[1] as $number) {
                    $written[(int) $number] = true;
                }
            }
        }
        ksort($written);

        self::assertSame(array_map(static fn(TitleEventAction $action): int => $action->value, TitleEventAction::cases()), array_keys($written));
    }

    public function testAFolderChangeWritesTheOldFolderAndAnUnchangedOneWritesNothing(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("UPDATE media_titles SET updated_at = 'later', title_path = '/m/A' WHERE id = 1");
        $this->exec("UPDATE media_titles SET title_path = '/m/B' WHERE id = 1");

        self::assertSame(['1:1:0:/m/A'], $this->column("SELECT media_title_id || ':' || action || ':' || actor || ':' || value FROM media_title_events"));
    }

    /** A tag a connection's sync turns on is read again by that sync, and the history records only a person's and Tabularr's. */
    public function testOnlyAPersonsTagIsRecorded(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES (5, 'k', 'K', 'k', 'now', 'now'), (6, 'l', 'L', 'l', 'now', 'now')");
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, changed_at) VALUES (1, 5, 'connection', '2', 'now'), (1, 6, 'person', '', 'now')");

        self::assertSame(['10:1:6'], $this->column("SELECT action || ':' || actor || ':' || value FROM media_title_events"));
    }

    /** The authority names who made the change on every row the write made, and on no earlier row. */
    public function testRecordNamesTheCauseOnTheRowsTheWriteMade(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'A', '/m/A', 'movie', 'now', 'now')");
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'tmdb', 'now')");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (9, 'abcd1234', 'running', 'now')");
        $history = new TitleHistory($this->main, $this->logger, new SqliteRunnerFactory());

        $written = $history->record(TitleChangeCause::task(9), function (): Result {
            $this->exec("UPDATE media_titles SET title_path = '/m/B' WHERE id = 1");
            $this->exec("UPDATE media_title_metadata_choices SET first_source = 'thetvdb' WHERE media_title_id = 1");

            return Result::successWithInt(2);
        });

        self::assertTrue($written->isSuccess());
        self::assertSame(['21:1:', '1:0:9', '21:0:9'], $this->column("SELECT action || ':' || actor || ':' || COALESCE(job_id, '') FROM media_title_events ORDER BY id"));
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => RowCast::string(array_values($row)[0] ?? null), $this->rows($sql));
    }
}
