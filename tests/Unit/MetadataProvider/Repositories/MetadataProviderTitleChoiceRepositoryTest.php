<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Hiding a title from Metadata Matches over a real schema: it is per provider type, leaves every
 * other decision as it was, survives a cleared decision, and only Unhide ends it.
 */
final class MetadataProviderTitleChoiceRepositoryTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Heat', '/movies/Heat (1995)', 'movie', 'now', 'now'),
            (2, 'Dark', '/tv/Dark', 'series', 'now', 'now')");
    }

    public function testHidingIsPerProviderAndKeepsTheOtherDecisions(): void
    {
        $choices = $this->repository();
        self::assertTrue($choices->markNotOnProvider(1, 'thetvdb', 'Heat (1995)')->isSuccess());

        self::assertTrue($choices->setHidden(1, 'thetvdb', true)->isSuccess());
        self::assertTrue($choices->setHidden(2, 'thetvdb', true)->isSuccess());

        self::assertSame([1, 2], $choices->hiddenIds('thetvdb', [1, 2])->getValue());
        self::assertSame([], $choices->hiddenIds('themoviedb', [1, 2])->getValue());
        self::assertSame([1 => 'Heat (1995)'], $choices->notOnProvider('thetvdb', [1, 2])->getValue());
    }

    public function testAClearedDecisionKeepsTheTitleHiddenUntilItIsUnhidden(): void
    {
        $choices = $this->repository();
        self::assertTrue($choices->confirm(2, 'thetvdb', '334824')->isSuccess());
        self::assertTrue($choices->setHidden(2, 'thetvdb', true)->isSuccess());

        self::assertTrue($choices->clearMatch(2, 'thetvdb')->isSuccess());
        self::assertSame([2], $choices->hiddenIds('thetvdb', [2])->getValue());

        self::assertTrue($choices->setHidden(2, 'thetvdb', false)->isSuccess());
        self::assertSame([], $choices->hiddenIds('thetvdb', [2])->getValue());
    }

    public function testUnhidingATitleWithNoChoicesWritesNothing(): void
    {
        self::assertTrue($this->repository()->setHidden(1, 'themoviedb', false)->isSuccess());

        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM metadataprovider_title_choices'));
    }

    private function repository(): MetadataProviderTitleChoiceRepository
    {
        return new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
    }
}
