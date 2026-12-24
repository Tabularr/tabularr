<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Content\UiNameKind;
use Site\Markdown\Highlighter;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\AppReferences;
use Site\Markdown\Ports\BlockMarkup;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\Ports\SectionHeading;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\View\Shots;
use Site\View\SiteBlocks;
use Tests\Support\Site\WritesSiteContent;

/**
 * Renders each piece of the page format as the site shows it.
 */
final class SiteMarkdownTest extends TestCase
{
    use WritesSiteContent;

    /** The page reference `Settings → General` as a page shows it, held on one line. */
    private const string HELD_GENERAL = "Settings\u{00A0}→\u{00A0}General";

    public function testAnAsteriskNameIsAUiNameAndAnUnderscoreIsEmphasis(): void
    {
        $html = $this->render('Choose *Run Task*, _not_ this.')->bodyHtml;

        self::assertStringContainsString('Choose <span class="ui-name">Run Task</span>, <em>not</em> this.', $html);
    }

    public function testAReferenceRendersTheAppsNameAsAUiName(): void
    {
        $rendered = $this->render(
            "## About {setting:library_read_only}\n\nSet {setting:library_read_only} on {page:Settings.General}, then [run {task:180b9ff0}](other.md) and `{setting:library_read_only}`.\n\n| {task:180b9ff0} |\n|---|\n| x |\n",
            names: new AppNames([
                'settings' => ['library_read_only' => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => '']],
                'tasks'    => ['180b9ff0' => ['label' => 'Extract Audio', 'description' => '']],
                'pages'    => ['Settings.General' => ['label' => 'Settings → General']],
            ]),
        );

        self::assertStringContainsString('<h2 id="about-library-access">About <span class="ui-name">Library Access</span></h2>', $rendered->bodyHtml);
        self::assertStringContainsString(
            'Set <span class="ui-name">Library Access</span> on <span class="ui-name">' . self::HELD_GENERAL . '</span>, then',
            $rendered->bodyHtml,
        );
        self::assertStringContainsString('<a href="/guides/g/other">run <span class="ui-name">Extract Audio</span></a>', $rendered->bodyHtml);
        self::assertStringContainsString('<code>{setting:library_read_only}</code>', $rendered->bodyHtml);
        self::assertStringContainsString('<th scope="col"><span class="ui-name">Extract Audio</span></th>', $rendered->bodyHtml);
        self::assertSame([], $rendered->problems);
    }

    /**
     * A renamed heading carries the names it had, and an address with one of them goes to it. The
     * contents list and a link inside the site go by the name it has.
     */
    public function testAHeadingAnswersToItsEarlierNames(): void
    {
        $rendered = $this->render("## MediaInfo and Matching\n<!-- earlier name: Metadata Enrichment -->\n<!-- earlier name: a-b -->\n\nText.\n\n### *Part*\n\n<!-- earlier name: Old Part -->\n\nMore.\n");

        self::assertStringContainsString('<h2 id="mediainfo-and-matching"><span id="a-b"></span><span id="metadata-enrichment"></span>MediaInfo and Matching</h2>', $rendered->bodyHtml);
        self::assertStringContainsString('<h3 id="part"><span id="old-part"></span>', $rendered->bodyHtml);
        self::assertStringNotContainsString('earlier name', $rendered->bodyHtml);
        self::assertSame(['mediainfo-and-matching', 'part'], $rendered->ids);
        self::assertSame(['MediaInfo and Matching', 'Part'], array_column($rendered->toc, 'text'));
        self::assertSame([], $rendered->problems);
    }

    /** An earlier name with no heading over it, or one the page uses already, would go nowhere or to two places. */
    public function testAnEarlierNameThatGoesToNoHeadingOrToTwoIsAProblem(): void
    {
        $form = ', and an earlier name reads <!-- earlier name: TEXT --> on a line of its own right under its heading';
        $taken = 'gives a heading the earlier name "One", which another heading of the page has or had';

        self::assertSame(['has <!-- earlier name: Old -->' . $form], $this->render("## One\n\nText.\n\n<!-- earlier name: Old -->\n")->problems);
        self::assertSame(['has <!-- earlier: Old -->' . $form], $this->render("## One\n<!-- earlier: Old -->\n")->problems);
        self::assertSame([$taken], $this->render("## One\n\n## Two\n<!-- earlier name: One -->\n")->problems);
        self::assertSame([str_replace('One', 'Old', $taken)], $this->render("## One\n<!-- earlier name: Old -->\n\n## Two\n<!-- earlier name: Old -->\n")->problems);
    }

    /**
     * A page or a task shows its icon at its first mention in each `##` section, and never in a
     * heading, in a link or on a setting.
     */
    public function testAPageOrATaskShowsItsIconAtItsFirstMentionInEachSection(): void
    {
        $rendered = $this->render(
            "{page:Settings.General} and {page:Settings.General}, {task:180b9ff0} and {setting:library_read_only}.\n\n"
            . "### A step down\n\n{page:Settings.General} again.\n\n"
            . "## On {page:Settings.General}\n\n[the {page:Settings.General}](other.md), then {page:Settings.General}.\n",
            names: AppNames::fromJson((string) json_encode([
                'settings' => ['library_read_only' => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => '']],
                'tasks'    => ['180b9ff0' => ['label' => 'Extract Audio', 'description' => '', 'icon' => 'fa-file-audio']],
                'pages'    => ['Settings.General' => ['label' => 'Settings → General', 'icon' => 'fa-sliders']],
            ])),
        );
        $icon = '<span class="ui-name"><span class="ui-keep"><i class="fa-solid fa-sliders ui-icon" aria-hidden="true"></i>' . self::HELD_GENERAL . '</span></span>';

        self::assertStringContainsString(
            '<p>' . $icon . ' and <span class="ui-name">' . self::HELD_GENERAL . '</span>, <span class="ui-name"><span class="ui-keep">'
            . '<i class="fa-solid fa-file-audio ui-icon" aria-hidden="true"></i>Extract</span> Audio</span> and <span class="ui-name">Library Access</span>.</p>',
            $rendered->bodyHtml,
        );
        self::assertStringContainsString('<p><span class="ui-name">' . self::HELD_GENERAL . '</span> again.</p>', $rendered->bodyHtml);
        self::assertStringContainsString('<h2 id="on-settings--general">On <span class="ui-name">' . self::HELD_GENERAL . '</span></h2>', $rendered->bodyHtml);
        self::assertStringContainsString('<a href="/guides/g/other">the <span class="ui-name">' . self::HELD_GENERAL . '</span></a>, then ' . $icon . '.', $rendered->bodyHtml);
        self::assertSame([], $rendered->problems);
    }

    public function testAnIconTheNamesFileSpellsBadlyIsLeftOut(): void
    {
        $html = $this->render('{page:Settings.General}', names: AppNames::fromJson((string) json_encode([
            'pages' => ['Settings.General' => ['label' => 'Settings → General', 'icon' => 'fa-x" onmouseover="x']],
        ])))->bodyHtml;

        self::assertStringContainsString('<span class="ui-name">' . self::HELD_GENERAL . '</span>', $html);
        self::assertStringNotContainsString('<i', $html);
        self::assertSame(
            '<span class="ui-keep"><i class="fa-solid fa-plug ui-icon" aria-hidden="true"></i>A&amp;B</span> &lt;C&gt;',
            SiteBlocks::withIcon('A&B <C>', 'fa-plug'),
        );
    }

    /**
     * A titled terminal block carries the terminal icon, a table of fields or options the options
     * icon in its first header cell only, and the two read-only lists a tick and a gold lock.
     */
    public function testATerminalBlockAndATableOfOptionsCarryTheirIcons(): void
    {
        $html = $this->render(
            "```console title=\"Terminal\"\n\$ ls\n```\n\n```console\n\$ pwd\n```\n\n"
            . "| Field | Shows |\n|---|---|\n| a | b |\n\n"
            . "| Step | Option |\n|---|---|\n| a | b |\n\n"
            . "| Works from the start | Waits for Read and Write |\n|---|---|\n| a | b |\n",
            names: AppNames::fromJson((string) json_encode(['icons' => [
                'tool-viewer' => 'fa-terminal', 'options' => 'fa-sliders', 'status-success' => 'fa-circle-check', 'locked' => 'fa-lock',
            ]])),
        )->bodyHtml;

        self::assertStringContainsString('<div class="label"><span><i class="fa-solid fa-terminal docs-code-icon" aria-hidden="true"></i>Terminal</span>', $html);
        self::assertSame(1, substr_count($html, 'docs-code-icon'), 'A block with no title has no label to carry the icon.');
        self::assertStringContainsString("<thead>\n<tr>\n<th scope=\"col\" class=\"caps\"><i class=\"fa-solid fa-sliders docs-th-icon\" aria-hidden=\"true\"></i>Field</th>", $html);
        self::assertStringContainsString("<th scope=\"col\" class=\"caps\">Step</th>\n<th scope=\"col\" class=\"caps\">Option</th>", $html);
        self::assertStringContainsString('<th scope="col"><i class="fa-solid fa-circle-check docs-th-icon" aria-hidden="true"></i>Works from the start</th>', $html);
        self::assertStringContainsString('<th scope="col"><i class="fa-solid fa-lock docs-th-icon docs-th-icon--gold" aria-hidden="true"></i>Waits for Read and Write</th>', $html);
    }

    /** A button is outlined and a menu item tinted at every mention, outside a heading or a link. */
    public function testAButtonIsOutlinedAndAMenuItemTintedAtEveryMention(): void
    {
        $rendered = $this->render(
            "Choose *Save Connection*, then *Save Connection* again, then *Manage Path Mappings…*, and set *Library Access*.\n\n"
            . "### *Save Connection* does it\n\n[*Save Connection*](other.md)\n",
            names: AppNames::fromJson((string) json_encode([
                'buttons'    => ['Save Connection'],
                'menu_items' => ['Manage Path Mappings'],
            ])),
        );

        self::assertStringContainsString(
            'Choose <span class="ui-name ui-button">Save Connection</span>, then <span class="ui-name ui-button">Save Connection</span> again, '
            . 'then <span class="ui-name ui-menu-item">Manage Path Mappings…</span>, and set <span class="ui-name">Library Access</span>.',
            $rendered->bodyHtml,
        );
        self::assertStringContainsString('<h3 id="save-connection-does-it"><span class="ui-name">Save Connection</span> does it</h3>', $rendered->bodyHtml);
        self::assertStringContainsString('<a href="/guides/g/other"><span class="ui-name ui-button">Save Connection</span></a>', $rendered->bodyHtml);
    }

    /**
     * A name the app shares between a button and another control draws plain, unless the page's
     * buttons header means the button. A setting that is a button, such as Empty Trash, draws as
     * that button.
     */
    public function testAButtonsHeaderAndASettingThatIsAButtonDrawOutlined(): void
    {
        $names = AppNames::fromJson((string) json_encode([
            'buttons'        => ['Empty Trash'],
            'either_buttons' => ['Hide'],
            'settings'       => ['trash.empty' => ['label' => 'Empty Trash', 'page' => 'Settings.Trash', 'description' => '']],
        ]));

        $plain  = $this->render("Choose *Hide*.\n", names: $names);
        $marked = $this->render("Choose *Hide…* or {setting:trash.empty}.\n", extra: "buttons:\n  - Hide\n", names: $names);

        self::assertStringContainsString('Choose <span class="ui-name">Hide</span>.', $plain->bodyHtml);
        self::assertStringContainsString('Choose <span class="ui-name ui-button">Hide…</span> or ', $marked->bodyHtml);
        self::assertStringContainsString('<span class="ui-name ui-button">Empty Trash</span>', $marked->bodyHtml);
        self::assertStringNotContainsString('<span class="ui-name">Empty Trash</span>', $marked->bodyHtml);
    }

    /** A name the app gives a button and something else draws as the button where the page calls it one. */
    public function testANameThatIsAlsoAnOptionIsAButtonWhereThePageCallsItOne(): void
    {
        $rendered = $this->render(
            "Press the *Skip* button. With *Skip* chosen, nothing is written.\n",
            names: AppNames::fromJson((string) json_encode(['either_buttons' => ['Skip']])),
        );

        self::assertStringContainsString(
            'Press the <span class="ui-name ui-button">Skip</span> button. With <span class="ui-name">Skip</span> chosen',
            $rendered->bodyHtml,
        );
    }

    /** Where a setting has an address, as in the app's help, the setting that is a button links to it and draws outlined. */
    public function testASettingThatIsAButtonKeepsItsAddress(): void
    {
        $names = AppNames::fromJson((string) json_encode([
            'buttons'  => ['Empty Trash'],
            'settings' => ['trash.empty' => ['label' => 'Empty Trash', 'page' => 'Settings.Trash', 'description' => '']],
        ]));
        $site = MarkdownPorts::site(sys_get_temp_dir(), $names)->references;
        $addressed = new readonly class ($site) implements AppReferences {
            public function __construct(private AppReferences $site) {}

            public function label(string $kind, string $key): ?string
            {
                return $this->site->label($kind, $key);
            }

            public function href(string $kind, string $key): ?string
            {
                return $kind === 'setting' ? '/settings/trash#' . $key : $this->site->href($kind, $key);
            }

            public function icon(string $kind, string $key): ?string
            {
                return $this->site->icon($kind, $key);
            }

            public function uiNameKind(string $name, bool $calledAButton = false): UiNameKind
            {
                return $this->site->uiNameKind($name, $calledAButton);
            }

            public function buttonGlyph(string $name): ?string
            {
                return $this->site->buttonGlyph($name);
            }
        };

        $rendered = $this->render("Choose {setting:trash.empty}.\n", names: $names, references: $addressed);

        self::assertStringContainsString('<a href="/settings/trash#trash.empty"><span class="ui-name ui-button">Empty Trash</span></a>', $rendered->bodyHtml);
    }

    /** A button the app draws as an icon alone carries that icon inside its outline, on one line. */
    public function testAnIconButtonDrawsItsIconInsideTheOutline(): void
    {
        $rendered = $this->render(
            "Choose *Retry failed files* or *Save Connection*.\n",
            names: AppNames::fromJson((string) json_encode([
                'buttons'      => ['Retry failed files', 'Save Connection'],
                'button_icons' => ['Retry failed files' => 'fa-rotate-right'],
            ])),
        );

        self::assertStringContainsString(
            '<span class="ui-name ui-button"><i class="fa-solid fa-rotate-right ui-button-icon" aria-hidden="true"></i>Retry failed files</span>',
            $rendered->bodyHtml,
        );
        self::assertStringContainsString('<span class="ui-name ui-button">Save Connection</span>', $rendered->bodyHtml);
    }

    /**
     * A task links to the manual page that claims it, except inside a link, where a second
     * link cannot nest, and on its own page.
     */
    public function testATaskLinksToItsManualPage(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md'                     => self::group('G', 1),
            'guides/g/page.md'                       => self::page('Page', 1, "Run {task:180b9ff0}, or [run {task:180b9ff0}](page.md), or {task:0a44d5f0}.
"),
            'manual/audio-tasks/_group.md'           => "---\ntitle: Audio\norder: 1\ncategory: audio\n---\n",
            'manual/audio-tasks/extract.md'          => self::page('Extract Audio', 1, "{task:180b9ff0} reads every track.
", "covers:
  - task:180b9ff0
"),
        ]);
        $names = new AppNames(['tasks' => [
            '180b9ff0' => ['label' => 'Extract Audio', 'description' => ''],
            '0a44d5f0' => ['label' => 'Library Stats', 'description' => ''],
        ]]);
        $scanner = new ContentScanner($root . '/content');
        $menu    = Menu::fromArray($scanner->scan()['menu']);
        $render  = new MarkdownRenderer($scanner, $menu, MarkdownPorts::site($root . '/public/shots', $names));
        $guide   = $menu->find('guides', 'g', 'page');
        $manual  = $menu->find('manual', 'audio-tasks', 'extract');
        self::assertNotNull($guide);
        self::assertNotNull($manual);

        $html = $render->render($guide)->bodyHtml;
        self::assertStringContainsString('Run <a class="ui-name" href="/manual/audio-tasks/extract">Extract Audio</a>, or', $html);
        self::assertStringContainsString('<a href="/guides/g/page">run <span class="ui-name">Extract Audio</span></a>', $html);
        self::assertStringContainsString('or <span class="ui-name">Library Stats</span>.', $html);
        self::assertStringContainsString('<span class="ui-name">Extract Audio</span> reads every track.', $render->render($manual)->bodyHtml);
    }

    public function testAnUnknownReferenceIsAProblemAndStaysAsWritten(): void
    {
        $rendered = $this->render('Set {setting:gone_key} and {task:_x_} and {page:Settings.Nowhere}.');

        self::assertStringContainsString('Set {setting:gone_key} and', $rendered->bodyHtml);
        self::assertSame([
            'names {setting:gone_key}, which Tabularr does not have',
            'names {page:Settings.Nowhere}, which Tabularr does not have',
        ], $rendered->problems);
    }

    public function testAlertsBecomeANoteAndACaution(): void
    {
        $html = $this->render("> [!NOTE]\n> **Bold lead.** Then text.\n\n> [!CAUTION]\n> Careful.\n\n> A plain quote.\n")->bodyHtml;

        self::assertMatchesRegularExpression('~<div class="callout"><svg[^>]*>.*?</svg><div><p><strong>Bold lead.</strong> Then text.</p></div></div>~s', $html);
        self::assertMatchesRegularExpression('~<div class="callout caution"><svg[^>]*>.*?</svg><div><p>Careful.</p></div></div>~s', $html);
        self::assertStringContainsString("<blockquote>\n<p>A plain quote.</p>\n</blockquote>", $html);
    }

    public function testAShotIsAFigureInTheDarkFileOrAFrameWhenItHasNoFile(): void
    {
        $html = $this->render(
            "![The dialog](shot:add-path \"Its caption\"){.narrow}\n\n![Not taken](shot:later)\n",
            ['add-path'],
        )->bodyHtml;

        self::assertStringContainsString(
            '<figure class="narrow"><div class="frame"><img data-shot src="/shots/dark/add-path.jpg" alt="The dialog"></div>'
            . '<figcaption>Its caption</figcaption></figure>',
            $html,
        );
        self::assertStringContainsString('<figure><div class="frame shot-missing"><span>Not taken</span></div></figure>', $html);
    }

    public function testAShotCarriesTheSizeOfItsFileAndAnotherFileCarriesNone(): void
    {
        self::assertMatchesRegularExpression('~^ width="[1-9][0-9]*" height="[1-9][0-9]*"$~', Shots::sizeAttributes(__DIR__ . '/../../../site/public/shots/dark/hero.jpg'));
        self::assertSame('', Shots::sizeAttributes(__FILE__));
        self::assertSame('', Shots::sizeAttributes(__DIR__ . '/no-such-shot.jpg'));
    }

    public function testATitledFenceGetsALabelAndACopyButton(): void
    {
        $html = $this->render("```console title=\"Debian and Ubuntu\"\n\$ sudo apt install x\n  done\n```\n\n```\nplain <b>\n```\n")->bodyHtml;

        self::assertStringContainsString(
            '<div class="code"><div class="label"><span>Debian and Ubuntu</span><button class="copy" type="button">Copy</button></div>'
            . "<pre data-lang=\"console\"><span class=\"p\">\$ </span>sudo apt install x\n<span class=\"c\">  done</span></pre></div>",
            $html,
        );
        self::assertStringContainsString('<div class="code code--bare"><pre>plain &lt;b&gt;</pre><button class="copy" type="button">Copy</button></div>', $html);
    }

    public function testAPageLinkBecomesItsSiteUrl(): void
    {
        $html = $this->render('[Other](other.md#a-heading) and [Up](../../manual/m/far.md)')->bodyHtml;

        self::assertStringContainsString('<a href="/guides/g/other#a-heading">Other</a>', $html);
        self::assertStringContainsString('<a href="/manual/m/far">Up</a>', $html);
    }

    public function testRawHtmlIsEscapedAndAnUnsafeLinkIsDropped(): void
    {
        $html = $this->render("<script>alert(1)</script>\n\n[x](javascript:alert(1)) <img src=x onerror=alert(1)>\n")->bodyHtml;

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testHeadingsTakeIdsFromTheirTextAndFillTheContents(): void
    {
        $page = $this->render("## Add a library\n\n### Its path\n\n#### Deep\n\n## Add a library\n");

        self::assertSame(['add-a-library', 'its-path', 'deep', 'add-a-library-1'], $page->ids);
        self::assertSame([
            ['level' => 2, 'id' => 'add-a-library', 'text' => 'Add a library'],
            ['level' => 3, 'id' => 'its-path', 'text' => 'Its path'],
            ['level' => 2, 'id' => 'add-a-library-1', 'text' => 'Add a library'],
        ], $page->toc);
        self::assertStringContainsString('<h2 id="add-a-library">Add a library</h2>', $page->bodyHtml);
    }

    public function testStepsNumberEachSectionBeforeTheBreak(): void
    {
        $html = $this->render("Intro.\n\n## One\n\nFirst.\n\n## Two\n\nSecond.\n\n---\n\n## After\n", [], "steps: true\n")->bodyHtml;

        self::assertStringStartsWith('<p>Intro.</p>', $html);
        self::assertStringContainsString(
            "<ol class=\"steps\">\n<li>\n<h2 id=\"one\">One</h2>\n<p>First.</p>\n</li>\n"
            . "<li>\n<h2 id=\"two\">Two</h2>\n<p>Second.</p>\n</li>\n</ol>",
            $html,
        );
        self::assertStringContainsString('<h2 id="after">After</h2>', $html);
        self::assertStringNotContainsString('<hr', $html);
    }

    public function testATableRenders(): void
    {
        self::assertStringContainsString('<th scope="col" class="caps">Where</th>', $this->render("| Where | Covers |\n|---|---|\n| A | B |\n")->bodyHtml);
    }

    public function testTheMarkupGetsEachSectionsHeadingEachStepsNumberATableAndACodeSpan(): void
    {
        $markup = new class implements BlockMarkup {
            /** @var list<string> */
            public array $calls = [];

            public function callout(string $kind, string $bodyHtml): string
            {
                return $bodyHtml;
            }

            public function code(string $language, string $title, string $codeHtml): string
            {
                return $codeHtml;
            }

            public function inlineCode(string $codeHtml): string
            {
                $this->calls[] = 'code ' . $codeHtml;

                return '[' . $codeHtml . ']';
            }

            public function caveat(): string
            {
                return '!';
            }

            public function inlineCodeKept(string $codeHtml): string
            {
                return $codeHtml;
            }

            public function table(string $sectionsHtml): string
            {
                $this->calls[] = 'table';

                return '<table>' . $sectionsHtml . '</table>';
            }

            public function section(?SectionHeading $heading, string $bodyHtml): string
            {
                $this->calls[] = 'section ' . ($heading === null ? '-' : $heading->id . ' ' . $heading->titleHtml);

                return $bodyHtml;
            }

            public function steps(string $itemsHtml): string
            {
                return $itemsHtml;
            }

            public function step(int $number, SectionHeading $heading, string $bodyHtml): string
            {
                $this->calls[] = 'step ' . $number . ' ' . $heading->id . ' ' . $heading->titleHtml;

                return $bodyHtml;
            }

            public function uiName(string $html, UiNameKind $kind, ?string $glyph = null): string
            {
                return $html;
            }

            public function reference(string $name, ?string $href, ?string $glyph): string
            {
                return $name;
            }

            public function pageList(string $summary, array $groups, int $level): string
            {
                return '';
            }

            public function tabs(int $number, array $tabs): string
            {
                return '';
            }

            public function fold(string $id, string $labelHtml, string $bodyHtml): string
            {
                return '';
            }
        };

        $this->render(
            "Intro with `a<b`.\n\n## One\n\nFirst.\n\n## *Two* steps\n\n| A |\n|---|\n| B |\n\n---\n\n## After\n\nLast.\n",
            [],
            "steps: true\n",
            null,
            $markup,
        );

        self::assertSame([
            'code a&lt;b',
            'section -',
            'step 1 one One',
            'table',
            'step 2 two-steps Two steps',
            'section after After',
        ], $markup->calls);
    }

    public function testAMarkedValueBecomesAPlaceholderInsideAnyToken(): void
    {
        self::assertSame(
            '<span class="p">$ </span>sudo chown <span class="v">media</span> <span class="v">/srv/a b</span>',
            Highlighter::highlight('console', '$ sudo chown [[media]] [[/srv/a b]]'),
        );
        self::assertSame(
            '<span class="k">path</span>: <span class="s">&quot;<span class="v">/srv/media</span>&quot;</span>',
            Highlighter::highlight('yaml', 'path: "[[/srv/media]]"'),
        );
        self::assertSame('a &lt;<span class="v">b &amp; c</span>&gt;', Highlighter::highlight('', 'a <[[b & c]]>'));
    }

    /** A placeholder is one token, so a number or a string never splits it and never takes its value. */
    public function testAPlaceholderIsOneTokenThatNoOtherTokenSplits(): void
    {
        self::assertSame(
            '<span class="k">PUID</span>: <span class="v">1000</span>',
            Highlighter::highlight('yaml', 'PUID: [[1000]]'),
        );
        self::assertSame(
            'x <span class="v">&apos;a&apos;</span> b',
            Highlighter::highlight('shell', "x [['a']] b"),
        );
    }

    /** A mark that reads two ways shows as written, and the content check names its line. */
    public function testAnAmbiguousMarkStaysAsWritten(): void
    {
        self::assertSame('<span class="p">$ </span>[[ -f x ]] &amp;&amp; echo y', Highlighter::highlight('console', '$ [[ -f x ]] && echo y'));
        self::assertSame('a[b[0]] [[]] [[x', Highlighter::highlight('', 'a[b[0]] [[]] [[x'));
    }

    public function testEveryAmbiguousMarkIsAProblemOfItsLine(): void
    {
        $code = implode("\n", [
            'ok [[value]] and [[/srv/a b]]',
            'if [[ -f x ]]; then',
            'print(a[b[0]])',
            'open [[value',
            '[[a [[b]]',
            'empty [[]]',
            'nested [[[a]]]',
            'ends with [[',
            'a [ [1, 2] ] list',
        ]);

        $problems = Highlighter::markProblems($code);

        self::assertSame([2, 3, 4, 5, 6, 7, 8], array_column($problems, 'line'));
        self::assertStringStartsWith('follows [[ with a space', $problems[0]['problem']);
        self::assertStringContainsString('a shell test as [ -f file ] or test -f file', $problems[0]['problem']);
        self::assertStringStartsWith('closes ]] with no [[ before it', $problems[1]['problem']);
        self::assertStringStartsWith('opens [[ and does not close it', $problems[2]['problem']);
        self::assertStringStartsWith('opens [[ inside a placeholder', $problems[3]['problem']);
        self::assertStringStartsWith('writes the empty placeholder [[]]', $problems[4]['problem']);
        self::assertStringStartsWith('writes the placeholder [[[a]], whose value holds a bracket', $problems[5]['problem']);
        self::assertStringStartsWith('opens [[ and does not close it', $problems[6]['problem']);
    }

    public function testABlockWithAPlaceholderSaysToReplaceItAndCopiesTheValue(): void
    {
        $html = $this->render("```console title=\"Owner\"\n\$ sudo chown [[media]] x\n```\n\n```\npath [[/srv]]\n```\n")->bodyHtml;

        self::assertStringContainsString(
            '<div class="label"><span>Owner</span><span class="code-actions"><span class="code-note">Replace the highlighted values</span>'
            . '<button class="copy" type="button">Copy</button></span></div>',
            $html,
        );
        self::assertStringContainsString('sudo chown <span class="v">media</span> x', $html);
        self::assertStringContainsString(
            '<div class="code"><div class="label"><span class="code-note">Replace the highlighted values</span><button class="copy" type="button">Copy</button></div><pre>path ',
            $html,
        );
        self::assertStringNotContainsString('[[', $html);
    }

    public function testTheHighlighterColorsTheFourLanguagesAndEscapesTheRest(): void
    {
        self::assertSame(
            '{<span class="k">&quot;id&quot;</span>: <span class="n">3</span>, <span class="k">&quot;on&quot;</span>: <span class="k">true</span>}',
            Highlighter::highlight('json', '{"id": 3, "on": true}'),
        );
        self::assertSame(
            '<span class="k">name</span>: <span class="s">&quot;x&quot;</span> <span class="c"># note</span>',
            Highlighter::highlight('yaml', 'name: "x" # note'),
        );
        self::assertSame(
            '<span class="k">import</span> requests <span class="c"># &lt;b&gt;</span>',
            Highlighter::highlight('python', 'import requests # <b>'),
        );
        self::assertSame('&lt;b&gt; &amp; x', Highlighter::highlight('php', '<b> & x'));
    }

    /**
     * A Settings path never leaves "Settings →" at the end of a line: in a sentence, in a table,
     * in a UI name, and in a page reference. A code span keeps what it holds.
     */
    public function testASettingsPathIsHeldOnOneLineWhereverThePageWritesIt(): void
    {
        $rendered = $this->render(
            "Open Settings → Media Tools → Custom Executable Paths, then *Settings → Title Tags*, {page:Settings.Tags}, and `Settings → Logs`.\n\n"
            . "| Where |\n|---|\n| System Settings → Privacy & Security |\n",
            names: new AppNames(['pages' => ['Settings.Tags' => ['label' => 'Settings → Title Tags']]]),
        );
        $held = "Settings\u{00A0}→\u{00A0}Title\u{00A0}Tags";

        self::assertStringContainsString("Open Settings\u{00A0}→\u{00A0}Media\u{00A0}Tools →\u{00A0}Custom\u{00A0}Executable\u{00A0}Paths, then", $rendered->bodyHtml);
        self::assertStringContainsString('<span class="ui-name">' . $held . '</span>, <span class="ui-name">' . $held . '</span>, and', $rendered->bodyHtml);
        self::assertStringContainsString('<code><span class="code-keep">Settings → Logs</span></code>', $rendered->bodyHtml);
        self::assertStringContainsString("System\u{00A0}Settings\u{00A0}→\u{00A0}Privacy\u{00A0}&amp;\u{00A0}Security", $rendered->bodyHtml);
        self::assertSame([], $rendered->problems);
    }

    /**
     * @param list<string> $shots
     */
    private function render(string $body, array $shots = [], string $extra = '', ?AppNames $names = null, ?BlockMarkup $markup = null, ?AppReferences $references = null): RenderedPage
    {
        $root = $this->writeSite([
            'guides/g/_group.md'  => self::group('G', 1),
            'guides/g/page.md'    => self::page('Page', 1, $body, $extra),
            'guides/g/other.md'   => self::page('Other', 2, "## A heading\n"),
            'manual/m/_group.md'  => self::group('M', 1),
            'manual/m/far.md'     => self::page('Far', 1),
        ], $shots);
        $scanner = new ContentScanner($root . '/content');
        $menu    = Menu::fromArray($scanner->scan()['menu']);
        $page    = $menu->find('guides', 'g', 'page');
        self::assertNotNull($page);

        $ports = MarkdownPorts::site($root . '/public/shots', $names ?? new AppNames([]));
        if ($markup !== null || $references !== null) {
            $ports = new MarkdownPorts($ports->links, $references ?? $ports->references, $ports->shots, $markup ?? $ports->markup);
        }

        return (new MarkdownRenderer($scanner, $menu, $ports))->render($page);
    }
}
