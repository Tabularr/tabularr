<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** What the comparisons with a provider's record read of a title besides its files. */
final class MatchEvidenceRepositoryTest extends LibraryMutationDatabaseTest
{
    /**
     * OWNER-IN-TABULARR-NAMES-SOURCE: each title's sources come back the most first, keyed by
     * title, and a title whose sources were never counted comes back with none.
     */
    public function testTheMetadataSourcesOfEachTitleComeBackTheMostFirst(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (1, 'One', 'one', '/tv/One', 'series', '2026-12-06', '2026-12-06'), (2, 'Two', 'two', '/tv/Two', 'series', '2026-12-06', '2026-12-06'), (3, 'Three', 'three', '/tv/Three', 'series', '2026-12-06', '2026-12-06')");
        $this->exec("INSERT INTO media_title_details (media_title_id, metadata_sources_json) VALUES (1, '{\"sonarr\":14,\"themoviedb\":6}'), (2, NULL)");

        $read = (new MatchEvidenceRepository($this->main, $this->logger, $this->factory))->metadataSources([1, 2, 3]);

        self::assertTrue($read->isSuccess());
        self::assertSame([1 => ['sonarr' => 14, 'themoviedb' => 6]], $read->getValue());
        self::assertSame([], (new MatchEvidenceRepository($this->main, $this->logger, $this->factory))->metadataSources([])->getValue());
    }
}
