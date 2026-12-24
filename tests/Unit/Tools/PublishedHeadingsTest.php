<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use PublishedHeadings;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/published-headings-core.php';

/**
 * Holds every page of the website to the headings it has published, so an old address that ends in
 * one still goes to its text, and each rule of the record to a case that breaks it.
 */
#[ReadsFolders('site/content')]
final class PublishedHeadingsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CONTENT = __DIR__ . '/../../../site/content';

    public function testEveryPageStillAnswersTheHeadingsItPublished(): void
    {
        $record = PublishedHeadings::read();
        self::assertGreaterThan(200, count($record), 'The record names the pages of the website.');

        $problems = PublishedHeadings::problems($record, PublishedHeadings::pagesOf(self::CONTENT));

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /** The bookmark that showed that a renamed heading loses its address. */
    public function testTheScanningPageStillAnswersMetadataEnrichment(): void
    {
        self::assertContains('metadata-enrichment', PublishedHeadings::read()['manual/settings/scanning.md']);
    }

    public function testARenamedHeadingIsAProblemUntilItKeepsItsEarlierName(): void
    {
        $record = PublishedHeadings::with([], ['manual/a.md' => "---\ntitle: A\n---\n\n## Metadata Enrichment\n\n### Twice\n\n### Twice\n"]);
        self::assertSame(['manual/a.md' => ['metadata-enrichment', 'twice', 'twice-1']], $record);

        $says = static fn(string $id, string $page = 'manual/a.md'): string => "site/content/{$page} no longer answers #{$id}, which the website published. Write <!-- earlier name: {$id}"
            . ' --> on a line of its own right under the heading that has its text now.';
        $page = "## MediaInfo and Matching\n\n### Twice\n\n### Twice\n";
        self::assertSame([$says('metadata-enrichment')], PublishedHeadings::problems($record, ['manual/a.md' => $page]));
        self::assertSame([], PublishedHeadings::problems($record, ['manual/a.md' => str_replace("Matching\n", "Matching\n<!-- earlier name: Metadata Enrichment -->\n", $page)]));
        self::assertSame([$says('twice-1')], PublishedHeadings::problems($record, ['manual/a.md' => "## Metadata Enrichment\n\n### Twice\n"]));

        // A page that moved answers for its old address, which sends a person on with the heading.
        $moved = "---\ntitle: B\nmoved_from:\n  - /manual/a\n---\n";
        self::assertSame([$says('twice', 'manual/b.md'), $says('twice-1', 'manual/b.md')], PublishedHeadings::problems($record, ['manual/b.md' => $moved . "## Metadata Enrichment\n"]));
        self::assertSame([], PublishedHeadings::problems($record, ['manual/c.md' => "## Another page\n"]), 'A page that is gone answers nothing.');
    }

    public function testTheRecordOnlyGrowsAndIsWrittenOnePageToALine(): void
    {
        $record = PublishedHeadings::with(['manual/b.md' => ['old']], ['manual/b.md' => "## New\n", 'manual/a.md' => "# No\n\n```\n## Code\n```\n", 'manual/none.md' => "Text.\n"]);
        $path = $this->createTemporaryDirectory('published-headings') . '/record.json';
        PublishedHeadings::write($record, $path);

        self::assertSame("{\n    \"manual/a.md\": [\"no\"],\n    \"manual/b.md\": [\"old\",\"new\"]\n}\n", file_get_contents($path));
        self::assertSame(['manual/a.md' => ['no'], 'manual/b.md' => ['old', 'new']], PublishedHeadings::read($path));
    }
}
