<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V311NorwegianBokmalName;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\LanguageUtils;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V311 spells every stored Norwegian Bokmal with its ring in each column that holds a language's
 * name, and leaves every other language, and a name that only begins the same, as it is.
 */
final class V311NorwegianBokmalNameTest extends LibraryMutationDatabaseTest
{
    public function testEveryStoredNameTakesTheRing(): void
    {
        $now = "'2026-12-08 00:00:00'";
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO media_title_details (media_title_id, original_language) VALUES (1, 'Norwegian Bokmal'), (2, 'Norwegian'), (3, 'Norwegian Bokmål')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, original_language, metadata_language, created_at, updated_at) VALUES
            (1, 5, 'sonarr', 'Norwegian Bokmal', 'Norwegian Bokmal', {$now}, {$now}),
            (2, 5, 'sonarr', 'English', 'English', {$now}, {$now})");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, original_language, created_at, updated_at) VALUES
            (1, 6, 'themoviedb', '10', 'search', 'Norwegian Bokmal', {$now}, {$now}),
            (2, 6, 'themoviedb', '20', 'search', 'Norwegian Nynorsk', {$now}, {$now})");
        $this->exec("INSERT INTO media_title_names (media_title_id, kind, language, name, name_normalized) VALUES
            (1, 'translation', 'Norwegian Bokmal', 'Navn', 'navn'),
            (2, 'translation', 'Norwegian', 'Navn', 'navn')");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, languages_json, created_at, updated_at) VALUES
            (1, 5, 'sonarr', 'a', '[\"Norwegian Bokmal\",\"English\"]', {$now}, {$now}),
            (2, 5, 'sonarr', 'b', '[\"Norwegian Bokmalx\"]', {$now}, {$now}),
            (3, 5, 'sonarr', 'c', '[]', {$now}, {$now})");

        $step = new V311NorwegianBokmalName();
        self::assertSame([311, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }

        self::assertSame(['Norwegian Bokmål', 'Norwegian', 'Norwegian Bokmål'], $this->column('SELECT original_language AS v FROM media_title_details ORDER BY media_title_id'));
        self::assertSame(['Norwegian Bokmål', 'English'], $this->column('SELECT original_language AS v FROM mediamanager_titles ORDER BY media_title_id'));
        self::assertSame(['Norwegian Bokmål', 'English'], $this->column('SELECT metadata_language AS v FROM mediamanager_titles ORDER BY media_title_id'));
        self::assertSame(['Norwegian Bokmål', 'Norwegian Nynorsk'], $this->column('SELECT original_language AS v FROM metadataprovider_titles ORDER BY media_title_id'));
        self::assertSame(['Norwegian Bokmål', 'Norwegian'], $this->column('SELECT language AS v FROM media_title_names ORDER BY media_title_id'));
        self::assertSame(
            ['["Norwegian Bokmål","English"]', '["Norwegian Bokmalx"]', '[]'],
            $this->column('SELECT languages_json AS v FROM mediamanager_files ORDER BY media_file_id'),
        );
    }

    /** The step writes the name Tabularr gives the language, so a later fetch leaves the row as the step wrote it. */
    public function testTheStepsNameIsTabularrsName(): void
    {
        self::assertSame((new LanguageUtils())->getNameFromIso2('NB'), V311NorwegianBokmalName::NEW_NAME);
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_column($this->rows($sql), 'v');
    }
}
