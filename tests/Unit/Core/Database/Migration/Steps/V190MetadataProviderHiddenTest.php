<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V190MetadataProviderHidden;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V190 adds the hidden time to a person's choices, keeps every choice, and a second run changes nothing. */
final class V190MetadataProviderHiddenTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-18 12:00:00';

    public function testItTargetsOneHundredNinety(): void
    {
        self::assertSame(190, (new V190MetadataProviderHidden())->targetVersion());
    }

    public function testTheColumnIsAddedOnceAndAChoiceKeepsItsDecision(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (1, 'thetvdb', '" . self::NOW . "', 'Show')");
        $step = new V190MetadataProviderHidden();
        $ddl = new SchemaDdlOperations($this->main, $this->logger);

        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());
        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());

        self::assertSame(
            [['not_on_provider_folder' => 'Show', 'hidden_at' => null]],
            $this->rows('SELECT not_on_provider_folder, hidden_at FROM metadataprovider_title_choices'),
        );
    }
}
