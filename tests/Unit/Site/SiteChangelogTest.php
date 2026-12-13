<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Changelog\Changelog;
use Site\Changelog\ChangelogReader;
use Site\Changelog\ChangelogVersion;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\SiteApp;
use Site\View\ChangelogView;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds the changelog reader to the form of `CHANGELOG.md`, and the highlights to its entries.
 */
final class SiteChangelogTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    private const string FIXTURE = <<<'MD'
        # Changelog

        Intro prose with a [link](docs/VERSIONING.md).

        ## [Unreleased]

        ### Added

        - **Desktop — the app opens in its own window.** The `.deb` carries it. See
          [the guide](docs/DESKTOP.md) and [the site](https://example.com/).

          A second paragraph with <b>markup</b>.
        - **Internal — a refactor nobody sees.** Plumbing.
        - A plain follow-on bullet that belongs to the refactor.
        - **Docs — a page.** Words.
        - **UI — a lead that spans
          two lines.** Body.
          - A nested item.
        - A plain follow-on bullet that belongs to the UI entry.

        ### Fixed

        - **Settings — the old page is gone**, and so is its entry.
        - **Security — logs hide your address.** They do.

        ## [0.1.0-beta] - 2026-07-26

        First release prose.

        ### Added

        - Settings → Status: a read-only page. It shows the version.
        - Restore refuses a newer backup.
        MD;

    public function testTheFixtureParsesIntoVersionsKindsAndEntries(): void
    {
        $versions = $this->reader('/missing')->parse(self::FIXTURE);

        self::assertSame(['next', '0.1.0-beta'], array_column($versions, 'slug'));
        self::assertSame(['Next version', '0.1.0-beta'], array_column($versions, 'label'), 'A version is written as the release is named.');
        self::assertSame([null, '2026-07-26'], array_column($versions, 'date'));

        $next = $versions[0]['entries'];
        self::assertSame(
            [
                ['Added', 'Desktop', 'The app opens in its own window.'],
                ['Added', 'UI', 'A lead that spans two lines.'],
                ['Fixed', 'Settings', 'The old page is gone'],
                ['Fixed', 'Security', 'Logs hide your address.'],
            ],
            array_map(static fn(array $e): array => [$e['kind'], $e['category'], $e['title']], $next),
        );
        self::assertSame('The app opens in its own window.', $next[0]['titleHtml']);
        self::assertStringContainsString('<code><span class="code-keep">.deb</span></code>', $next[0]['bodyHtml']);
        self::assertStringContainsString("See\nthe guide and <a href=\"https://example.com/\">the site</a>", $next[0]['bodyHtml']);
        self::assertStringContainsString('<p>A second paragraph with &lt;b&gt;markup&lt;/b&gt;.</p>', $next[0]['bodyHtml']);
        self::assertStringContainsString('<li>A nested item.</li>', $next[1]['bodyHtml']);
        self::assertStringContainsString('<li>A plain follow-on bullet that belongs to the UI entry.</li>', $next[1]['bodyHtml']);
        self::assertSame('<p>and so is its entry.</p>', $next[2]['bodyHtml']);

        self::assertSame(
            [
                [null, 'Settings → Status: a read-only page.', '<p>It shows the version.</p>'],
                [null, 'Restore refuses a newer backup.', ''],
            ],
            array_map(static fn(array $e): array => [$e['category'], $e['title'], $e['bodyHtml']], $versions[1]['entries']),
        );
    }

    /** Right after a release nothing is in progress, and a page would show an empty version. */
    public function testAnUnreleasedBlockThatShowsNoEntryIsLeftOut(): void
    {
        $release = "## [0.1.0-beta] - 2026-12-01\n\nThe first release.\n\n### Added\n\n- **UI — One.** A.\n";
        $reader  = $this->reader('/missing');

        self::assertSame(['0.1.0-beta'], array_column($reader->parse("## [Unreleased]\n\n" . $release), 'slug'));
        self::assertSame(['0.1.0-beta'], array_column($reader->parse("## [Unreleased]\n\n### Fixed\n\n- **Internal — Two.** B.\n\n" . $release), 'slug'));
        self::assertSame(['next', '0.1.0-beta'], array_column($reader->parse("## [Unreleased]\n\n### Fixed\n\n- **UI — Two.** B.\n\n" . $release), 'slug'));
    }

    public function testBeforeYouUpdateIsAKindOfItsOwnAndStaysFirst(): void
    {
        $versions = Changelog::fromArray($this->reader('/missing')->parse(
            "## [0.2.0-beta] - 2026-12-20\n\n### Before You Update\n\n- **Settings — A setting went away.** Choose another.\n\n### Added\n\n- **UI — One.** A.\n",
        ));
        $version = $versions->find('0.2.0-beta');

        self::assertNotNull($version);
        self::assertSame(['Before You Update', 'Added'], array_keys($version->entriesByKindAndCategory()));
    }

    public function testEachEntryHasAnAnchorUniqueInItsVersion(): void
    {
        $versions = $this->reader('/missing')->parse(self::FIXTURE . "\n## [0.0.9] - 2026-07-01\n\n### Added\n\n- **UI — Same.** A\n\n### Fixed\n\n- **UI — Same.** B\n");

        self::assertSame(
            ['the-app-opens-in-its-own-window', 'a-lead-that-spans-two-lines', 'the-old-page-is-gone', 'logs-hide-your-address'],
            array_column($versions[0]['entries'], 'anchor'),
        );
        self::assertSame(['same', 'same-1'], array_column($versions[2]['entries'], 'anchor'));
    }

    public function testHighlightsJoinTheirEntriesInTheOrderTheyAreListed(): void
    {
        $root = $this->writeSite(['changelog/next.md' => self::highlights('next', ['Logs hide your address', 'the app opens in its own window.'])]);
        file_put_contents($root . '/CHANGELOG.md', self::FIXTURE);

        $read = $this->reader($root)->read();
        self::assertSame([], $read['problems']);

        $next = Changelog::fromArray($read['versions'])->find('next');
        self::assertNotNull($next);
        self::assertSame('What landed.', $next->summary);
        self::assertSame([3, 0], $next->highlights);
        self::assertSame(['Added', 'Fixed'], array_keys($next->highlightsByKind()));
    }

    public function testAHighlightThatMatchesNoEntryOrTwoIsAProblem(): void
    {
        $twice = str_replace('Restore refuses a newer backup.', "Restore refuses a newer backup.\n- Restore refuses a newer backup.", self::FIXTURE);
        $root  = $this->writeSite([
            'changelog/next.md'       => self::highlights('next', ['Nothing like this', 'Logs hide your address.', 'Logs hide your address.']),
            'changelog/0.1.0-beta.md' => self::highlights('0.1.0', ['Restore refuses a newer backup.']),
            'changelog/9.9.9.md'      => self::highlights('9.9.9', []),
            'changelog/broken.md'     => "---\nversion: broken\nhighlights: nope\ncolor: teal\n---\n",
        ]);
        file_put_contents($root . '/CHANGELOG.md', $twice);

        $problems = $this->reader($root)->read()['problems'];
        sort($problems);

        self::assertSame([
            'changelog/0.1.0-beta.md has version "0.1.0", and its file name says "0.1.0-beta"',
            'changelog/0.1.0-beta.md highlights "Restore refuses a newer backup.", which matches 2 entries of 0.1.0-beta',
            'changelog/9.9.9.md names no version in CHANGELOG.md',
            'changelog/broken.md names no version in CHANGELOG.md',
            'changelog/next.md highlights "Logs hide your address." twice',
            'changelog/next.md highlights "Nothing like this", which matches 0 entries of Next version',
        ], $problems);
    }

    public function testTheRealChangelogAndItsHighlightsHaveNoProblem(): void
    {
        $read = SiteData::changelogReader(self::SITE)->read();

        self::assertSame([], $read['problems'], implode("\n", $read['problems']));
        self::assertContains('0.1.0-beta', array_column($read['versions'], 'slug'));
        self::assertGreaterThan(10, array_sum(array_map(static fn(array $version): int => count($version['entries']), $read['versions'])), 'Too few entries parsed, so the reader lost the format.');

        foreach ($read['versions'] as $version) {
            if ($version['date'] !== null) {
                self::assertNotSame([], $version['highlights'], $version['slug'] . ' has no highlights file.');
            }
            foreach ($version['entries'] as $entry) {
                self::assertNotContains($entry['category'], ChangelogReader::HIDDEN_CATEGORIES);
                self::assertNotSame('', trim($entry['title']));
                self::assertDoesNotMatchRegularExpression('~href="(?!https?://)~', $entry['titleHtml'] . $entry['bodyHtml'], $entry['title']);
            }
        }
    }

    public function testEveryBoldLeadOutsideTheHiddenCategoriesBecomesAnEntry(): void
    {
        $source = (string) file_get_contents(self::SITE . '/../CHANGELOG.md');
        $next   = substr($source, (int) strpos($source, '## [Unreleased]'));
        $next   = substr($next, 0, (int) strpos($next, "\n## [", 1));
        preg_match_all('/^- \*\*([A-Za-z][A-Za-z\/ ]*) — /m', $next, $m);
        $shown = array_filter($m[1], static fn(string $c): bool => !in_array($c, ChangelogReader::HIDDEN_CATEGORIES, true));

        $versions = array_column(SiteData::changelogReader(self::SITE)->read()['versions'], 'entries', 'slug');
        self::assertCount(count($shown), $versions['next'] ?? []);
    }

    public function testTheChangelogPagesRender(): void
    {
        $app    = new SiteApp(self::SITE, SiteData::load(self::SITE));
        $newest = SiteData::changelogReader(self::SITE)->read()['versions'][0];

        $highlights = $app->handle(new Request('GET', '/changelog'));
        self::assertSame(200, $highlights->status);
        self::assertStringContainsString('<a href="/changelog" aria-current="page">Changelog</a>', $highlights->body);
        self::assertMatchesRegularExpression('~<a class="btn small release-more" href="/changelog/' . preg_quote($newest['slug'], '~') . '">(?:Show all [\d,]+ changes|Show the one change) in this version</a>~', $highlights->body, 'A version with one change, such as the first entry under Unreleased, names it alone.');
        self::assertSame($newest['slug'] === 'next', str_contains($highlights->body, '<span class="release-pill">In progress</span>'));
        self::assertMatchesRegularExpression('~<time datetime="\d{4}-\d{2}-\d{2}">[A-Z][a-z]+ \d+, \d{4}</time>~', $highlights->body);

        $full = $app->handle(new Request('GET', '/changelog/' . $newest['slug']));
        self::assertSame(200, $full->status);
        self::assertStringContainsString('<details class="area-list">', $full->body);
        $before = ChangelogView::kindKey(ChangelogVersion::BEFORE_YOU_UPDATE);
        foreach (array_slice(explode('<div data-kind="', $full->body), 1) as $kind) {
            self::assertSame(
                str_starts_with($kind, $before . '"') && str_contains($kind, '<details'),
                str_contains($kind, '<details class="area-list" open'),
                'Only Before You Update opens its lists, because a reader acts on it before updating.',
            );
        }
        $actsFirst = array_filter($newest['entries'], static fn(array $entry): bool => $entry['kind'] === ChangelogVersion::BEFORE_YOU_UPDATE);
        // The highlights list every version, so only the newest one's section is read, because an
        // older version on the page has Before You Update entries of its own.
        $newestSection = (string) strstr((string) strstr($highlights->body, '<h2 id="' . $newest['slug'] . '">'), '<section class="release">', true)
            ?: (string) strstr($highlights->body, '<h2 id="' . $newest['slug'] . '">');
        self::assertNotSame('', $newestSection);
        self::assertSame($actsFirst !== [], str_contains($newestSection, '<div data-kind="' . $before . '">'), 'The highlights show every Before You Update entry.');
        self::assertSame(0, preg_match('~<script(?![^>]*\bsrc=)|\sstyle=|<style~', $full->body), 'An inline script or style breaks under the policy.');

        foreach (['/changelog/nothing', '/changelog/next/more', '/changelog/Unreleased'] as $path) {
            self::assertSame(404, $app->handle(new Request('GET', $path))->status, $path);
        }
    }

    private function reader(string $root): ChangelogReader
    {
        return new ChangelogReader($root . '/CHANGELOG.md', $root . '/content/changelog');
    }

    /**
     * @param list<string> $titles
     */
    private static function highlights(string $version, array $titles): string
    {
        $list = implode('', array_map(static fn(string $t): string => '  - "' . $t . "\"\n", $titles));

        return "---\nversion: \"{$version}\"\nsummary: What landed.\nhighlights:" . ($titles === [] ? " []\n" : "\n" . $list) . "---\n";
    }
}
