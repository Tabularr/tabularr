<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AffectedDocs;
use Site\Content\AppNames;
use Site\Content\Covers;
use Tests\Support\Docs\DocsTree;

/**
 * Holds every topic doc and the websites' README to what its `covers` header names, so a move
 * cannot orphan an entry. `SitePagesTest` holds the site's pages to the same rule.
 */
final class DocsCoversTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The documents outside `docs/` that declare what they cover. */
    private const array READMES = ['site/README.md', 'presets/README.md', 'feedback/README.md'];

    public function testEveryEntryADocCoversNamesSomethingReal(): void
    {
        $covers = Covers::forRepository(self::ROOT, AppNames::fromFile(self::ROOT . '/site/' . AppNames::FILE));
        $problems = [];
        $seen = 0;
        foreach (self::documents() as $doc) {
            foreach (AffectedDocs::coversOf((string) file_get_contents(self::ROOT . '/' . $doc)) as $entry) {
                $seen++;
                $problem = $covers->problem($entry);
                if ($problem !== null) {
                    $problems[] = $doc . ' covers ' . $entry . ', ' . $problem;
                }
            }
        }

        self::assertGreaterThan(300, $seen, 'the docs declare almost no covers, so the read has collapsed.');
        self::assertSame([], $problems);
    }

    public function testDocsAffectedReadsEveryDocumentThatDeclaresCovers(): void
    {
        $unread = array_values(array_filter(
            self::documents(),
            static fn(string $doc): bool => array_filter(
                AffectedDocs::SOURCES,
                static fn(string $source): bool => $doc === $source || str_starts_with($doc, $source . '/'),
            ) === [],
        ));

        self::assertSame([], $unread, 'tools/docs-affected.php never lists these documents.');
    }

    /** @return list<string> */
    private static function documents(): array
    {
        return [...array_values((new DocsTree(self::ROOT))->topicDocs()), ...self::READMES];
    }
}
