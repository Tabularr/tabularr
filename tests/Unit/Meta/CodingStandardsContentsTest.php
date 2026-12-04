<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;

/**
 * The Contents list of `docs/CODING_STANDARDS.md` names every section and subsection, in order.
 *
 * A reader picks a section from that list, so a heading missing from it is a rule nobody finds.
 */
final class CodingStandardsContentsTest extends TestCase
{
    private const string STANDARDS = __DIR__ . '/../../../docs/CODING_STANDARDS.md';

    public function testTheContentsListEverySectionInOrder(): void
    {
        $text = (string) file_get_contents(self::STANDARDS);

        $headings = self::headingsAfterContents($text);
        self::assertGreaterThan(40, count($headings), 'the scan found almost no headings, so its input has collapsed.');

        self::assertSame($headings, self::contentsEntries($text), 'The Contents list and the headings disagree.');
    }

    public function testTheSlugMatchesGithubAnchors(): void
    {
        self::assertSame('frontend-htmx-and-mercure-first', self::slug('Frontend: HTMX and Mercure first'));
        self::assertSame('secrets--sensitiveparameter', self::slug('Secrets — `#[\SensitiveParameter]`'));
    }

    /** @return list<string> Each `##` and `###` heading after Contents, as its depth and anchor. */
    private static function headingsAfterContents(string $text): array
    {
        $body = (string) preg_replace('/^```.*?^```/ms', '', $text);
        $after = substr($body, (int) strpos($body, "\n## Contents\n") + 1);
        preg_match_all('/^(#{2,3}) (.+)$/m', $after, $matches, PREG_SET_ORDER);

        $headings = [];
        foreach (array_slice($matches, 1) as [, $hashes, $heading]) {
            $headings[] = strlen($hashes) . ' ' . self::slug($heading);
        }

        return $headings;
    }

    /** @return list<string> Each Contents entry, as its depth and the anchor it links. */
    private static function contentsEntries(string $text): array
    {
        $start = strpos($text, "\n## Contents\n");
        self::assertNotFalse($start, 'the Contents heading is missing.');
        $section = substr($text, $start + 13);
        $section = substr($section, 0, (int) strpos($section, "\n## "));
        preg_match_all('/^( *)- \[.+\]\(#([a-z0-9_-]+)\)$/m', $section, $matches, PREG_SET_ORDER);

        $entries = [];
        foreach ($matches as [, $indent, $anchor]) {
            $entries[] = ($indent === '' ? '2' : '3') . ' ' . $anchor;
        }

        return $entries;
    }

    /** GitHub's anchor for a heading, as `TopicDocReferencesTest` computes it. */
    private static function slug(string $heading): string
    {
        return str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 _-]/u', '', mb_strtolower($heading)));
    }
}
