<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V180MetadataProviderNotOnProvider;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/** V180 adds the not on provider decision to a person's choices, keeps every choice, and a second run changes nothing. */
final class V180MetadataProviderNotOnProviderTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-15 12:00:00';

    public function testItTargetsOneHundredSeventyNine(): void
    {
        self::assertSame(180, (new V180MetadataProviderNotOnProvider())->targetVersion());
    }

    public function testTheColumnsAreAddedOnceAndAChoiceKeepsItsMatch(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '10', '" . self::NOW . "')");
        $step = new V180MetadataProviderNotOnProvider();
        $ddl = new SchemaDdlOperations($this->main, $this->logger);

        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());
        self::assertTrue($step->apply($this->db, $ddl, $this->logger)->isSuccess());

        self::assertSame(
            [['provider_id' => '10', 'not_on_provider_at' => null, 'not_on_provider_folder' => null]],
            $this->rows('SELECT provider_id, not_on_provider_at, not_on_provider_folder FROM metadataprovider_title_choices'),
        );
    }
}
