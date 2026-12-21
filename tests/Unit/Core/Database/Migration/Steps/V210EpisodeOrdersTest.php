<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V210EpisodeOrders;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\BeforeEpisodeOrderGroups;
use Tests\Support\BeforeTitleHistory;
use Tests\Support\Database\ChangeCountsBeforeV279;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/** V206 adds the orders and the marks, deletes nothing, and gives the new event to chat targets alone. */
final class V210EpisodeOrdersTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        ChangeCountsBeforeV279::main($this->db);
        BeforeEpisodeOrderGroups::main($this->db);
        NamesBeforeTableFamilies::main($this->db);
        BeforeTitleHistory::main($this->db);
        $this->exec('DROP TABLE metadataprovider_episode_orders');
        $this->exec('DROP INDEX idx_mediaserver_entries_shown_episode');
        // The index V285 widened holds columns this step adds, so it goes back to its shape of V92.
        $this->exec('DROP INDEX idx_mediaserver_entries_media_entry');
        $this->exec('CREATE INDEX idx_mediaserver_entries_media_entry ON mediaserver_entries(media_entry_id)');
        // The step was written against the provider row that held the episode map's counts until V373.
        EpisodeMapOnTheProviderRow::main($this->db);
        foreach (CurrentSchema::EPISODE_ORDER_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $this->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
            }
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episodes_fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        foreach (['discord', 'ntfy', 'apprise', 'webhook', 'script'] as $index => $kind) {
            $this->exec("INSERT INTO notification_targets (id, name, kind) VALUES ({$index}, '{$kind}', '{$kind}')");
        }
    }

    public function testItAddsWhatTheViewsReadAndKeepsEveryRow(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame(210, (new V210EpisodeOrders())->targetVersion());
        self::assertNotSame('', (new V210EpisodeOrders())->describe());
        self::assertSame([['provider_id' => '10', 'episode_lists_fetched_at' => null]], $this->rows('SELECT provider_id, episode_lists_fetched_at FROM metadataprovider_titles'));
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_episode_orders'));
        self::assertSame([], $this->rows('SELECT shown_episode, shown_episode_since, shown_episode_notified_at, shown_episode_hidden_at FROM mediaserver_entries'));
        self::assertSame([['job_id' => 0]], $this->rows('SELECT job_id FROM metadata_merge_debts'), 'The next scan finds the wrong episodes.');
    }

    public function testChatTargetsReceiveTheNewEventAndAWebhookAndAScriptDoNot(): void
    {
        $this->apply();

        self::assertSame(['apprise', 'discord', 'ntfy'], array_column($this->rows("SELECT t.kind FROM notification_subscriptions s JOIN notification_targets t ON t.id = s.target_id WHERE s.event_kind = 'episode.mismatch' ORDER BY t.kind"), 'kind'));
    }

    private function apply(): void
    {
        $applied = (new V210EpisodeOrders())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
