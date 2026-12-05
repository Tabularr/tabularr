<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use Tests\Support\Docs\DocsTree;

/**
 * Every reference to a section of a topic doc under `docs/` names a heading that exists.
 *
 * Code comments and documents cite a section by its heading, as `CODING_STANDARDS
 * "Logging"` or `TASK_ENGINE.md "Task identity"`, or link one by its anchor. A heading is a
 * stable anchor, and this test is what keeps that true when a section is renamed, merged or
 * moved out. Records under `docs/` keep the headings they were written with.
 */
final class TopicDocReferencesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const string SELF = 'tests/Unit/Meta/TopicDocReferencesTest.php';

    private const array EXTENSIONS = ['php', 'md', 'js', 'mjs', 'cjs', 'ps1', 'sh', 'py', 'rs', 'css', 'iss', 'json5', 'neon', 'toml', 'service', 'template', 'yml'];

    /**
     * The upstream crates the desktop window takes in place of the published ones, whose text cites
     * none of these docs, as when a `Cargo.toml` puts `readme = "README.md"` above a quoted value.
     */
    private const string VENDORED_CRATES = 'desktop/crates/';

    /** A quoted `README.md` section is the repository README's, since `docs/README.md` is an index. */
    private const string ROOT_README = 'README.md';

    /** A doc name stands alone or follows `docs/`, never another folder or a word. */
    private const string BEFORE_NAME = '(?:(?<=docs\x2F)|(?<![A-Za-z0-9_\x5C\x2F.-]))';

    public function testEveryQuotedSectionNameMatchesAHeading(): void
    {
        $docs = ['README' => self::ROOT_README] + self::docsTree()->topicDocs();
        $headings = array_map(self::headingsOf(...), $docs);
        $dangling = [];
        $seen = 0;
        foreach (self::sourceTexts() as $path => $text) {
            preg_match_all('/' . self::BEFORE_NAME . self::citedName($docs) . '\s*(?:§\s*)?"([^"]{2,200})"/', $text, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $doc = $match[1] !== '' ? $match[1] : $match[2];
                $quoted = $match[3];
                $seen++;
                $name = self::flatten($quoted);
                if (!self::matchesAHeading($name, $headings[$doc])) {
                    $dangling[] = $path . ': ' . $doc . ' "' . $name . '"';
                }
            }
        }

        self::assertGreaterThan(100, $seen, 'the scan found almost no references, so its input has collapsed.');
        self::assertSame([], array_values(array_unique($dangling)), 'These references name no heading of their topic doc.');
    }

    public function testEveryAnchorResolvesToAHeading(): void
    {
        $docs = self::docsTree()->topicDocs();
        $slugs = array_map(static fn(string $path): array => array_map(self::slug(...), self::headingsOf($path)), $docs);
        $names = implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), array_keys($docs)));
        $dangling = [];
        $seen = 0;
        foreach (self::sourceTexts() as $path => $text) {
            preg_match_all('/' . self::BEFORE_NAME . '(' . $names . ')\.md#([a-z0-9_-]+)/', $text, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $doc, $anchor]) {
                $seen++;
                if (!in_array($anchor, $slugs[$doc], true)) {
                    $dangling[] = $path . ': ' . $doc . '.md#' . $anchor;
                }
            }
        }

        foreach ($docs as $doc => $path) {
            preg_match_all('/\]\(#([a-z0-9_-]+)\)/', (string) file_get_contents(self::ROOT . '/' . $path), $matches);
            foreach ($matches[1] as $anchor) {
                $seen++;
                if (!in_array($anchor, $slugs[$doc], true)) {
                    $dangling[] = $path . ': #' . $anchor;
                }
            }
        }

        self::assertGreaterThan(50, $seen, 'the scan found almost no anchors, so its input has collapsed.');
        self::assertSame([], array_values(array_unique($dangling)), 'These anchors resolve to no heading.');
    }

    public function testTheMatcherAcceptsAPrefixAtAWordBoundaryAndNothingLooser(): void
    {
        $headings = ['Paths — `PathNormalizer` is the single normalizer', 'Logging'];

        self::assertTrue(self::matchesAHeading('Paths', $headings));
        self::assertTrue(self::matchesAHeading('Logging', $headings));
        self::assertFalse(self::matchesAHeading('Path', $headings));
        self::assertFalse(self::matchesAHeading('Factories', $headings));
        self::assertTrue(self::matchesAHeading('Color Tokens', ['2. Color Tokens']));
        self::assertFalse(self::matchesAHeading('Color tokens', ['2. Color Tokens']));
        self::assertSame('settings-storage--one-owner-per-key', self::slug('Settings storage — one owner per key'));
    }

    public function testRecordsAndTopicDocsAreToldApart(): void
    {
        $tree = self::docsTree();
        $docs = $tree->topicDocs();

        self::assertArrayHasKey('CODING_STANDARDS', $docs);
        self::assertArrayHasKey('README', $docs);
        self::assertFalse($tree->isRecord('docs/CODING_STANDARDS.md'));
        self::assertTrue($tree->isRecord('docs/integrations/example.sh'));
        self::assertFalse($tree->isRecord('src/Kernel/Bootstrap.php'));
        self::assertTrue($tree->isRecord('docs/SOME' . '_THING_PLAN.md'));
        self::assertTrue($tree->isRecord('docs/' . 'mockups/panel/index.html'));
    }

    /**
     * A pattern for a cited doc name: any name with `.md`, or a name of two or more words
     * without it, each with an optional comma. A bare one-word name such as `API` is ordinary
     * text.
     *
     * @param array<string, string> $docs
     */
    private static function citedName(array $docs): string
    {
        $all = array_map(static fn(string $name): string => preg_quote($name, '/'), array_keys($docs));
        $compound = array_filter($all, static fn(string $name): bool => str_contains($name, '_'));

        return '(?:(' . implode('|', $all) . ')\.md,?|(' . implode('|', $compound) . ')(?![A-Za-z0-9_.]),?)';
    }

    private static function docsTree(): DocsTree
    {
        return new DocsTree(self::ROOT);
    }

    /** @return list<string> */
    private static function headingsOf(string $path): array
    {
        $text = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents(self::ROOT . '/' . $path));
        preg_match_all('/^#{1,6} (.+)$/m', $text, $matches);

        return array_values(array_filter($matches[1], static fn(string $h): bool => !str_starts_with($h, '...')));
    }

    /**
     * Whether a cited name is a heading, or its start at a word boundary. A section number
     * such as `9a. ` may be left out.
     *
     * @param list<string> $headings
     */
    private static function matchesAHeading(string $name, array $headings): bool
    {
        foreach ($headings as $numbered) {
            foreach (array_unique([$numbered, (string) preg_replace('/^\d+[a-z]?\.\s+/', '', $numbered)]) as $heading) {
                if ($heading === $name) {
                    return true;
                }
                if (str_starts_with($heading, $name) && preg_match('/^[\s:,(—-]/u', substr($heading, strlen($name))) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** GitHub's anchor for a heading. */
    private static function slug(string $heading): string
    {
        $lower = mb_strtolower($heading);

        return str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 _-]/u', '', $lower));
    }

    /**
     * A quoted name joined back into one line, after a comment wrapped it or a PHP string
     * concatenation split it.
     */
    private static function flatten(string $quoted): string
    {
        $unsplit = (string) preg_replace("/'\\s*\\.\\s*'/", '', $quoted);
        $joined = (string) preg_replace('/\s*\n\s*(?:\*|\/\/|#)?\s*/', ' ', $unsplit);

        return trim($joined);
    }

    /** @return array<string, string> */
    private static function sourceTexts(): array
    {
        $tree = self::docsTree();
        $texts = [];
        foreach (self::trackedFiles() as $relative) {
            if (!in_array(pathinfo($relative, PATHINFO_EXTENSION), self::EXTENSIONS, true)
                && !in_array($relative, ['CLAUDE.md', 'AGENTS.md'], true)) {
                continue;
            }
            if ($relative === self::SELF || $tree->isRecord($relative) || str_ends_with($relative, '.min.js')
                || str_starts_with($relative, self::VENDORED_CRATES)) {
                continue;
            }
            $text = @file_get_contents(self::ROOT . '/' . $relative);
            if ($text !== false && !str_contains($text, "\0")) {
                $texts[$relative] = $text;
            }
        }
        self::assertGreaterThan(1000, count($texts), 'the source walk found almost nothing, so its input has collapsed.');

        return $texts;
    }

    /** @return list<string> */
    private static function trackedFiles(): array
    {
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::ROOT)) . ' ls-files 2>&1', $output, $status);
        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here: ' . implode(' ', $output));
        }

        return $output;
    }
}
