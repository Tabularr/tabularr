<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\Steps\V302ShortenLongPaths;
use App\Core\Database\Migration\Steps\V303RenameFilesTaskName;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\SchemaDdlOperations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\OwedTablesBeforeTheLedger;

/**
 * Every step that renames a task gives the new label to a trigger the trigger wizard named,
 * `<source>: <label>` with a number from 2 when the name was taken, and keeps a name a person gave,
 * such as one that goes on after the label with a number and more words.
 *
 * V271 and V274 shipped in 0.1.0-beta, which no step may change, and every release's database is
 * past them, so only the steps an update from a release runs are held to this here.
 */
final class TaskRenameStepsKeepNamedTriggersTest extends LibraryMutationDatabaseTest
{
    /** @return array<string, array{MigrationStep, array<string, array{0: string, 1: string}>}> */
    public static function steps(): array
    {
        return [
            'V302' => [new V302ShortenLongPaths(), V302ShortenLongPaths::LABELS],
            'V303' => [new V303RenameFilesTaskName(), V303RenameFilesTaskName::LABELS],
            'V310 lock tasks and Set Episode Order' => [new V310EpisodeOrderGroupRules(), V310EpisodeOrderGroupRules::TASK_LABELS],
        ];
    }

    /** @param array<string, array{0: string, 1: string}> $labels */
    #[DataProvider('steps')]
    public function testOnlyTheWizardsNamesTakeTheNewLabel(MigrationStep $step, array $labels): void
    {
        $suffixes = [
            '' => true,
            ' 2' => true,
            ' 12' => true,
            ' 1' => false,
            ' 02' => false,
            ' 2b' => false,
            ' 10 seconds later' => false,
            ' 3 and 4' => false,
            ', every night' => false,
        ];
        $expected = [];
        foreach ($labels as $key => [$old, $new]) {
            foreach ($suffixes as $suffix => $renamed) {
                $name = 'Sonarr: ' . $old . $suffix;
                $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", str_replace("'", "''", $name), $key));
                $expected[] = $renamed ? 'Sonarr: ' . $new . $suffix : $name;
            }
        }

        if ($step instanceof V310EpisodeOrderGroupRules) {
            // V310 owes its merges in the table V363 later moved into the owed work ledger.
            OwedTablesBeforeTheLedger::create($this->db);
        }
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }

        self::assertSame($expected, array_column($this->rows('SELECT name FROM triggers ORDER BY id'), 'name'));
    }
}
