<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Api\ApiReference;
use Site\Changelog\Changelog;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuPage;
use Site\Search\SearchIndexBuilder;
use Tests\Support\Site\WritesSiteContent;

/**
 * A fold renders closed, stands where a step or a tab holds it, and holds nothing a reader who
 * skips it would need.
 */
final class SiteFoldTest extends TestCase
{
    use WritesSiteContent;

    public function testAFoldRendersAsAClosedDisclosureWithItsBlocksAndALabelOfCodeSpans(): void
    {
        $rendered = $this->render("Before.\n\n<!-- fold What does `sudo` do? -->\n\nIt runs *Run Task* as <root>.\n\n<!-- /fold -->\n\nAfter.\n");

        self::assertSame([], $rendered->problems);
        self::assertSame(['What does sudo do?'], $rendered->folds);
        self::assertStringContainsString('<details class="docs-fold" id="what-does-sudo-do"><summary>', $rendered->bodyHtml);
        self::assertStringNotContainsString('<details class="docs-fold" id="what-does-sudo-do" open', $rendered->bodyHtml);
        self::assertStringContainsString('<span>What does <code><span class="code-keep">sudo</span></code> do?</span></summary>', $rendered->bodyHtml);
        self::assertStringContainsString('<p>It runs <span class="ui-name">Run Task</span> as &lt;root&gt;.</p></div></details>', $rendered->bodyHtml);
        self::assertStringContainsString('<p>Before.</p>', $rendered->bodyHtml);
        self::assertStringContainsString('<p>After.</p>', $rendered->bodyHtml);
        self::assertSame([], $rendered->toc);
    }

    public function testAFoldStandsInAStepAndInATab(): void
    {
        $rendered = $this->render(
            "## One\n\nDo it.\n\n<!-- fold What is it? -->\nA thing.\n<!-- /fold -->\n\n"
            . "<!-- tabs -->\n<!-- tab Linux -->\nOn Linux.\n\n<!-- fold What is Linux? -->\nA system.\n<!-- /fold -->\n\n<!-- tab Windows -->\nOn Windows.\n<!-- /tabs -->\n",
            "steps: true\n",
        );

        self::assertSame([], $rendered->problems);
        self::assertSame(['What is it?', 'What is Linux?'], $rendered->folds);
        self::assertMatchesRegularExpression('~<li>.*id="what-is-it".*</li>~s', $rendered->bodyHtml);
        self::assertMatchesRegularExpression('~data-panel="linux">.*id="what-is-linux".*data-panel="windows"~s', $rendered->bodyHtml);
    }

    public function testAFoldsAnchorNeverTakesAHeadingsAndStaysOutOfTheLinkTargets(): void
    {
        $rendered = $this->render("## What is it?\n\nText.\n\n<!-- fold What is it? -->\nA thing.\n<!-- /fold -->\n");

        self::assertSame([], $rendered->problems);
        self::assertStringContainsString('<h2 id="what-is-it">', $rendered->bodyHtml);
        self::assertStringContainsString('<details class="docs-fold" id="what-is-it-1">', $rendered->bodyHtml);
        self::assertSame(['what-is-it'], $rendered->ids);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedFolds(): iterable
    {
        yield 'no label' => ["<!-- fold -->\nText.\n<!-- /fold -->\n", 'a label is a question'];
        yield 'a label that asks nothing' => ["<!-- fold Services -->\nText.\n<!-- /fold -->\n", 'a label is a question'];
        yield 'an open backtick' => ["<!-- fold What is `sudo? -->\nText.\n<!-- /fold -->\n", 'backtick'];
        yield 'empty' => ["<!-- fold What is it? -->\n<!-- /fold -->\n", 'empty'];
        yield 'not closed' => ["<!-- fold What is it? -->\nText.\n", 'does not close'];
        yield 'not opened' => ["Text.\n\n<!-- /fold -->\n", 'did not open'];
        yield 'nested' => ["<!-- fold What is it? -->\nText.\n<!-- fold Why is it? -->\nMore.\n<!-- /fold -->\n<!-- /fold -->\n", 'inside a fold'];
        yield 'two with one label' => ["<!-- fold What is it? -->\nA.\n<!-- /fold -->\n\n<!-- fold What is it? -->\nB.\n<!-- /fold -->\n", 'two folds'];
        yield 'inside a list' => ["- Item\n\n  <!-- fold What is it? -->\n  Text.\n  <!-- /fold -->\n", 'inside another block'];
        yield 'a heading' => ["<!-- fold What is it? -->\n### Part\n\nText.\n<!-- /fold -->\n", 'a heading'];
        yield 'a caution' => ["<!-- fold What is it? -->\n> [!CAUTION]\n> Careful.\n<!-- /fold -->\n", 'a caution'];
        yield 'a command to copy' => ["<!-- fold What is it? -->\n```console title=\"Terminal\"\n\$ rm x\n```\n<!-- /fold -->\n", 'a step'];
        yield 'tabs' => ["<!-- fold What is it? -->\n<!-- tabs -->\n<!-- tab A -->\nA.\n<!-- tab B -->\nB.\n<!-- /tabs -->\n<!-- /fold -->\n", 'tab comment'];
    }

    #[DataProvider('refusedFolds')]
    public function testThePageCheckRefuses(string $body, string $problem): void
    {
        $problems = implode("\n", $this->render($body)->problems);

        self::assertStringContainsString($problem, $problems);
    }

    public function testAnOutputSampleWithNoTitleAndANoteStayInAFold(): void
    {
        $rendered = $this->render("<!-- fold What is it? -->\n```console\n\$ id\nuid=1000\n```\n\n> [!NOTE]\n> A note.\n<!-- /fold -->\n");

        self::assertSame([], $rendered->problems);
    }

    public function testSearchGivesAFoldItsOwnRecordAndKeepsItsTextOutOfTheSection(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/page.md'   => self::page('Page', 1, "## One\n\nShown words.\n\n<!-- fold What does `sudo` do? -->\nIt runs a command as root.\n<!-- /fold -->\n\nMore words.\n"),
        ]);
        $menu    = Menu::fromArray((new ContentScanner($root . '/content'))->scan()['menu']);
        $empty   = new ApiReference(['title' => '', 'descriptionHtml' => '', 'groups' => [], 'errors' => [], 'errorExamples' => [], 'scopes' => [], 'webhooks' => []]);
        $render  = static fn(MenuPage $page): RenderedPage => (new MarkdownRenderer(new ContentScanner($root . '/content'), $menu, MarkdownPorts::site($root . '/public/shots', new AppNames([]))))->render($page);
        $records = SearchIndexBuilder::build($menu, $empty, new Changelog([]), $render);

        self::assertSame(
            [
                ['G', 'Page', '/guides/g/page', 'About Page.'],
                ['G / Page', 'One', '/guides/g/page#one', 'Shown words. More words.'],
                ['G / Page', 'What does sudo do?', '/guides/g/page#what-does-sudo-do', 'It runs a command as root.'],
            ],
            array_map(static fn(array $r): array => [$r['place'], $r['title'], $r['url'], $r['text']], $records),
        );
    }

    private function render(string $body, string $extra = ''): RenderedPage
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/page.md'   => self::page('Page', 1, $body, $extra),
        ]);
        $scanner = new ContentScanner($root . '/content');
        $menu    = Menu::fromArray($scanner->scan()['menu']);
        $page    = $menu->find('guides', 'g', 'page');
        self::assertNotNull($page);

        return (new MarkdownRenderer($scanner, $menu, MarkdownPorts::site($root . '/public/shots', new AppNames([]))))->render($page);
    }
}
