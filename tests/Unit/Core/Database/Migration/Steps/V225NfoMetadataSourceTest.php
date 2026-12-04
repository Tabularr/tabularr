<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V225NfoMetadataSource;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\NamesBeforeTableFamilies;

/**
 * V225 gives each NFO file its status, owes a merge of the titles NFO files speak for, and gives
 * TVmaze's id an order of its own. Applying it twice changes nothing more.
 */
final class V225NfoMetadataSourceTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        NamesBeforeTableFamilies::main($this->db);
        foreach (['status_json', 'file_name', 'numbers_differ'] as $column) {
            $this->exec('ALTER TABLE nfo_files DROP COLUMN ' . $column);
        }
        $this->exec('ALTER TABLE owed_title_merges DROP COLUMN data_went');
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', 'n', 'n'), (2, '/tv/Other', 'series', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, locked, written_hash, content_hash, created_at, updated_at) VALUES
            (1, '/tv/Show/tvshow.nfo', 'series', 1, 1, 1, 'read', 1, NULL, x'01', 'n', 'n'),
            (2, '/tv/Show/Show - S01E01.nfo', 'episode', 1, 1, 1, 'read', 0, NULL, NULL, 'n', 'n'),
            (3, '/tv/Show/Show - S01E02.nfo', 'episode', 1, 1, 1, 'wrong_root', 0, NULL, NULL, 'n', 'n'),
            (4, '/tv/Show/Show - S01E03.nfo', 'episode', 1, 1, 1, 'not_nfo', 0, NULL, NULL, 'n', 'n'),
            (5, '/tv/Show/Show - S01E04.nfo', 'episode', 1, 1, 1, NULL, 0, NULL, NULL, 'n', 'n'),
            (6, '/tv/Show/Show - S01E05.nfo', 'episode', NULL, 1, 1, 'read', 0, x'02', x'02', 'n', 'n')");
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, numbers_fit, created_at, updated_at) VALUES (2, 1, 0, 'n', 'n'), (6, 1, 1, 'n', 'n')");
    }

    public function testEachFileHasItsStatusAndItsTitleOwesAMerge(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame(
            ['tvshow.nfo' => '["read","locked"]', 'Show - S01E01.nfo' => '["numbers_differ"]', 'Show - S01E02.nfo' => '["unreadable"]', 'Show - S01E03.nfo' => '["not_nfo"]', 'Show - S01E04.nfo' => null, 'Show - S01E05.nfo' => '["written"]'],
            array_column($this->rows('SELECT file_name, status_json FROM nfo_files ORDER BY id'), 'status_json', 'file_name'),
        );
        self::assertSame([['media_title_id' => 1, 'generation' => 1, 'data_went' => 0]], $this->rows('SELECT media_title_id, generation, data_went FROM owed_title_merges'));
    }

    /** A stored field order keeps what it says, and TVmaze's id takes the main one. */
    public function testTheStoredFieldOrdersGiveTvmazesIdTheMainOrder(): void
    {
        $this->setting('metadata.source_precedence', '["plex","servarr"]');
        $this->setting('metadata.field_precedence', '{"tvdb_id":["servarr","plex"]}');

        $this->apply();
        $this->apply();

        self::assertSame('{"tvdb_id":["servarr","plex"],"tvmaze_id":["plex","servarr"]}', $this->stored());
    }

    public function testAnOrderOfTvmazesIdAndOrdersThatAreNotStoredStayAsTheyAre(): void
    {
        $this->apply();
        self::assertNull($this->stored());

        $this->setting('metadata.field_precedence', '{"tvmaze_id":["plex"]}');
        $this->apply();
        self::assertSame('{"tvmaze_id":["plex"]}', $this->stored());
    }

    private function setting(string $key, string $value): void
    {
        $this->exec("DELETE FROM app_settings WHERE setting_key = '{$key}'");
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('{$key}', '{$value}')");
    }

    private function stored(): mixed
    {
        return $this->rows("SELECT setting_value FROM app_settings WHERE setting_key = 'metadata.field_precedence'")[0]['setting_value'] ?? null;
    }

    private function apply(): void
    {
        $step = new V225NfoMetadataSource();
        self::assertSame(225, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }
}
