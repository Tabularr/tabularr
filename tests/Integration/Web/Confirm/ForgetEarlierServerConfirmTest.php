<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\MediaServer\EarlierServers\EarlierServers;
use App\Web\Confirm\ForgottenServer;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;
use Tests\Support\Web\ControllerDatabaseTest;

/** Forget Earlier Server lists what it deletes about the server of before, and keeps the server of now. */
final class ForgetEarlierServerConfirmTest extends ControllerDatabaseTest
{
    use AssertsConsequences;

    public function testForgetListsWhatItDeletesAndKeepsTheServerOfNow(): void
    {
        $this->insert('connections', ['id' => 7, 'config_key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex', 'properties_json' => '{"plex.machine_identifier":"now"}']);
        foreach (['before', 'now'] as $server) {
            $this->insert('mediaserver_field_locks', ['connection_id' => 7, 'server_id' => $server, 'show_remote_id' => '9', 'remote_id' => '10', 'kind' => 'episode', 'field' => 'title', 'text_hash' => 'h', 'locked_at' => '2026-11-25 00:00:00']);
            $this->insert('mediaserver_order_changes', ['connection_id' => 7, 'server_id' => $server, 'guid' => 'plex://show/1', 'title' => 'Show', 'order_before' => '', 'order_before_name' => 'Library', 'order_after' => 'tvdbDvd', 'order_after_name' => 'TheTVDB DVD', 'changed_at' => '2026-11-25 00:00:00']);
        }
        self::assertNotFalse($this->db->exec("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, state_json, read_at) VALUES ('plex-1', 1, '[]', '{\"server\":\"before\"}', '2026-11-25 00:00:00')"));
        $earlier = $this->service(EarlierServers::class);

        $result = null;
        $writes = WriteRecorder::during($this->db, static function () use ($earlier, &$result): void {
            $result = $earlier->forget('plex-1', 'Plex', 'before');
        });

        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertConfirmListsTheWrites(ForgottenServer::cases(), $writes, ['app_table_changes.changes' => 'a cache version']);
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM mediaserver_field_locks WHERE server_id = 'now'"));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM mediaserver_order_changes WHERE server_id = 'now'"));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediaserver_field_locks WHERE server_id = \'before\''));
        self::assertDirectoryExists(AppDataRoot::resolve());
    }
}
