<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V211AudioReleaseFacts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Library\Extensions\FileTypeService;
use Tests\Support\LibraryMutationDatabaseTest;

/** V211 empties the facts read from a music file's name and nothing a person or a video holds. */
final class V211AudioReleaseFactsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-24 12:00:00';
    private const string FACTS = "'webdl', 1080, 'WEBDL-1080p', 'nf', 'Round', 'Hybrid', 1, 1, 'v2'";

    public function testItTargetsItsVersionAndTheAppsOwnAudioExtensions(): void
    {
        self::assertSame(211, (new V211AudioReleaseFacts())->targetVersion());
        self::assertGreaterThanOrEqual(211, SchemaMigrator::SCHEMA_VERSION);
        self::assertNotSame('', (new V211AudioReleaseFacts())->describe());
        self::assertSame(
            [],
            array_diff(V211AudioReleaseFacts::AUDIO_EXTENSIONS, FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO)),
        );
    }

    public function testItEmptiesEveryAudioExtensionAndNoOther(): void
    {
        // The step's own list, frozen at version 211, decides, because an extension FileTypeService
        // learns later, such as mpc, belonged to no audio file the step ran over.
        $extensions = [...V211AudioReleaseFacts::AUDIO_EXTENSIONS, 'MP3', 'mkv', 'mp4', 'srt', 'jpg', 'cue', '', 'mpc', 'dsf'];
        foreach ($extensions as $id => $extension) {
            $this->release($id + 1, $extension);
        }

        $this->apply();
        $this->apply();

        foreach ($extensions as $id => $extension) {
            $audio = in_array(strtolower($extension), V211AudioReleaseFacts::AUDIO_EXTENSIONS, true);
            self::assertSame($audio ? [null, null, null, null, null, null, 0, 0, null] : ['webdl', 1080, 'WEBDL-1080p', 'nf', 'Round', 'Hybrid', 1, 1, 'v2'], $this->values($id + 1), $extension);
        }
    }

    public function testItKeepsEditedRowsOverridesNotesAndTheStamp(): void
    {
        $this->release(1, 'mp3', editedAt: self::NOW);
        $this->release(2, 'mp3', overrides: '["release_group"]');
        $this->release(3, 'mp3');
        $before = [$this->values(1), $this->values(2)];

        $this->apply();

        self::assertSame($before, [$this->values(1), $this->values(2)]);
        self::assertSame(
            [['notes' => 'Mine', 'revision_real' => 2, 'overrides_json' => '[]', 'parsed_from' => 'x', 'parser_version' => 1]],
            $this->rows('SELECT notes, revision_real, overrides_json, parsed_from, parser_version FROM media_file_releases WHERE media_file_id = 3'),
        );
    }

    public function testAFailedWriteFailsTheStep(): void
    {
        $this->exec('DROP TABLE media_file_releases');

        self::assertTrue((new V211AudioReleaseFacts())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isFailure());
    }

    private function apply(): void
    {
        $applied = (new V211AudioReleaseFacts())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
    }

    private function release(int $id, string $extension, ?string $editedAt = null, string $overrides = '[]'): void
    {
        $now = self::NOW;
        $edited = $editedAt === null ? 'NULL' : "'{$editedAt}'";
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/m/{$id}.{$extension}', '{$id}.{$extension}', '{$extension}', 1, 1, '{$now}')");
        $this->exec('INSERT INTO media_file_releases (media_file_id, source, resolution, quality_name, streaming_service, release_group, edition, proper, repack, version, notes, revision_real, overrides_json, parsed_from, parser_version, edited_at, created_at, updated_at)'
            . " VALUES ({$id}, " . self::FACTS . ", 'Mine', 2, '{$overrides}', 'x', 1, {$edited}, '{$now}', '{$now}')");
    }

    /** @return list<mixed> */
    private function values(int $id): array
    {
        return array_values($this->rows('SELECT source, resolution, quality_name, streaming_service, release_group, edition, proper, repack, version FROM media_file_releases WHERE media_file_id = ' . $id)[0]);
    }
}
