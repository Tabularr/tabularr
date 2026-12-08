<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R78LockTaskHandles;
use App\Core\Database\Migration\Steps\V271LockTaskNames;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V271 lets the record of metadata locks hold a movie's, and renames what Tabularr named after the
 * two lock tasks' former labels, and nothing a person named.
 */
final class V271LockTaskNamesTest extends LibraryMutationDatabaseTest
{
    public function testTheRecordOfLocksTakesAMovieAndKeepsEveryLock(): void
    {
        $this->exec('DROP TABLE mediaserver_field_locks');
        $this->exec("CREATE TABLE mediaserver_field_locks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                connection_id INTEGER NOT NULL,
                server_id TEXT NOT NULL,
                show_remote_id TEXT NOT NULL,
                remote_id TEXT NOT NULL,
                kind TEXT NOT NULL CHECK (kind IN ('episode', 'season', 'show')),
                field TEXT NOT NULL CHECK (field IN ('title', 'summary')),
                text_hash TEXT NOT NULL,
                job_id INTEGER,
                locked_at TEXT NOT NULL,
                UNIQUE (connection_id, server_id, remote_id, field),
                FOREIGN KEY (connection_id) REFERENCES connections(id),
                FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL
            )");
        $this->exec("INSERT INTO mediaserver_field_locks (id, connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at)
            VALUES (7, 2, 'server-a', '900', '5101', 'episode', 'title', 'h', 41, '2026-11-30 10:00:00')");

        $this->applyTwice();

        $this->exec("INSERT INTO mediaserver_field_locks (connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, locked_at)
            VALUES (2, 'server-a', '700', '700', 'movie', 'title', 'h', '2026-11-30 10:00:00')");
        self::assertSame(
            [['id' => 7, 'kind' => 'episode', 'job_id' => 41], ['id' => 8, 'kind' => 'movie', 'job_id' => null]],
            $this->rows('SELECT id, kind, job_id FROM mediaserver_field_locks ORDER BY id'),
        );
        self::assertSame(2, $this->main->getDb()->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediaserver_field_locks' AND name LIKE 'idx_%'"));
    }

    public function testThePresetsAndTriggersTheAppNamedTakeTheNewLabels(): void
    {
        foreach ([
            ['20c92dd9', 'Default - Lock Episode Titles and Summaries in Plex'],
            ['20c92dd9', 'Schedule - Lock Episode Titles and Summaries in Plex - 20261130-101500'],
            ['20c92dd9', 'Lock Episode Titles and Summaries in Plex, my way'],
            ['f716a4f8', 'Default - Unlock Episode Titles and Summaries in Plex'],
            ['f716a4f8', 'Default - Unlock Titles and Summaries in Plex'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }
        foreach ([['20c92dd9', 'Sonarr: Lock Episode Titles and Summaries in Plex'], ['20c92dd9', 'Sonarr: Lock Episode Titles and Summaries in Plex 2'], ['20c92dd9', 'My lock']] as [$key, $name]) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, $key));
        }

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Lock Titles and Summaries in Plex',
                'Schedule - Lock Titles and Summaries in Plex - 20261130-101500',
                'Lock Episode Titles and Summaries in Plex, my way',
                'Default - Unlock Episode Titles and Summaries in Plex',
                'Default - Unlock Titles and Summaries in Plex',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
            'A preset whose new name its task has already keeps its name.',
        );
        self::assertSame(
            ['Sonarr: Lock Titles and Summaries in Plex', 'Sonarr: Lock Titles and Summaries in Plex 2', 'My lock'],
            array_column($this->rows('SELECT name FROM triggers ORDER BY id'), 'name'),
        );
    }

    /**
     * Each new label is the one schema step 310 renames to the task's label now, and
     * the runtime step gives its events the handle of the step's label.
     */
    public function testTheNewLabelsAreTheTasksLabels(): void
    {
        $registry = new TaskRegistry();
        foreach (V271LockTaskNames::LABELS as $key => [$old, $new]) {
            self::assertSame([$new, $registry->get($key)?->getLabel()], V310EpisodeOrderGroupRules::LOCK_TASK_LABELS[$key], $key);
            self::assertSame(TaskDefinition::handleOf($new), R78LockTaskHandles::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V271LockTaskNames::LABELS), R78LockTaskHandles::HANDLES);
    }

    private function applyTwice(): void
    {
        $step = new V271LockTaskNames();
        self::assertSame(271, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
