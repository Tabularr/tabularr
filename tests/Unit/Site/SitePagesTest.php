<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\AppNames;
use Site\Content\ContentChecker;
use Site\Content\ContentScanner;
use Site\Content\Covers;
use Site\Content\LinkChecker;
use Site\Content\UiNames;
use Site\Data\SiteData;
use Site\Menu\Menu;
use Site\SiteApp;
use Tests\Support\Site\WritesSiteContent;

/**
 * Holds every page of `site/content/` to the page format, and proves the check finds each fault.
 */
final class SitePagesTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    public function testTheSiteContentHasNoProblem(): void
    {
        $scan = (new ContentScanner(self::SITE . '/content'))->scan();
        $menu = Menu::fromArray($scan['menu']);
        self::assertNotNull(
            $menu->find('guides', 'getting-started', 'your-first-hour'),
            'The check found no "Your first hour" page, so it is reading the wrong folder.',
        );

        self::assertSame([], ContentChecker::forSite(self::SITE)->check());
    }

    /** A button drawn plain outside a heading is a problem, and the check names it once. */
    public function testAButtonDrawnPlainOutsideAHeadingIsFound(): void
    {
        $names = AppNames::fromJson((string) json_encode(['buttons' => ['Mark Reviewed', 'Save']]));
        $html  = '<h3><span class="ui-name">Save</span> first</h3><p><span class="ui-name">Mark Reviewed</span>, '
            . '<span class="ui-name ui-button">Save</span>, <span class="ui-name">Library Access</span>, <span class="ui-name">Mark  Reviewed</span></p>';

        self::assertSame(['Mark Reviewed'], ContentChecker::plainButtons($html, $names));
    }

    /** A page's buttons header names only what the app shares between a button and another control. */
    public function testAButtonsHeaderNamesOnlyASharedButton(): void
    {
        $names = AppNames::fromJson((string) json_encode(['buttons' => ['Save'], 'either_buttons' => ['Hide']]));
        $root  = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, '', "buttons:\n  - Hide\n  - Save\n  - Nowhere\n"),
        ]);

        self::assertSame([
            'guides/g/a.md names Save in its buttons header, which is not a name Tabularr gives a button and another control',
            'guides/g/a.md names Nowhere in its buttons header, which is not a name Tabularr gives a button and another control',
        ], $this->contentChecker($root, $names)->check());
    }

    public function testTheCheckReadsTheAppsNamesAndItsSources(): void
    {
        $names = AppNames::fromFile(self::SITE . '/' . AppNames::FILE);
        $ui    = UiNames::fromRepository(dirname(self::SITE), $names);

        self::assertGreaterThan(100, count($names->toArray()['settings'] ?? []), 'The names file holds too few settings to have been read.');
        self::assertSame('Settings → General', $names->label('page', 'Settings.General'));
        // A view's button, an enum's option, a menu item with its ellipsis and a page's last part.
        foreach (['Run Task', '30 Days', 'Edit Filter Presets', 'Libraries'] as $name) {
            self::assertTrue($ui->has($name), $name . ' is not among the names the app shows.');
        }
        self::assertFalse($ui->has('Run Tusk'));
    }

    public function testAGuideOrManualPageMustSayWhatItCoversAndEveryEntryMustBeReal(): void
    {
        $names = new AppNames(['settings' => ['library_read_only' => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => '']]]);
        $root  = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/none.md'   => self::page('None', 1, '', "covers: []\n"),
            'guides/g/bad.md'    => self::page('Bad', 2, '', "covers: [content/gone.md, ../outside, setting:library_read_only, setting:gone, route:/api/v1/nowhere, Content]\n"),
            'guides/g/one.md'    => self::page('One', 3, '', "covers: content/guides/g/one.md\n"),
            'api/a/_group.md'    => self::group('A', 1),
            'api/a/free.md'      => self::page('Free', 1, '', "covers: []\n"),
        ]);

        self::assertSame([
            'guides/g/bad.md covers content/gone.md, which does not exist',
            'guides/g/bad.md covers ../outside, which is not a path under the repository',
            'guides/g/bad.md covers setting:gone, which Tabularr does not have',
            'guides/g/bad.md covers route:/api/v1/nowhere, which Tabularr does not have',
            'guides/g/bad.md covers Content, which does not exist',
            'guides/g/none.md has no covers header, which a guide or a manual page needs',
        ], $this->contentChecker($root, $names)->check());
        self::assertNull((new Covers($root, $names, ['/api/v1/jobs']))->problem('route:/api/v1/jobs'));
        self::assertTrue(Covers::isId('page:Settings.General'));
        self::assertFalse(Covers::isId('src/Web/page:x.php'));
    }

    public function testAHelpTopicMustNameADialogAPageASubjectOrATaskAnAnchorOfItsPageAndOneClaimer(): void
    {
        $names = new AppNames([
            'pages'   => ['Settings.Libraries' => ['label' => 'Settings → Libraries'], 'Tasks' => ['label' => 'Task Dashboard']],
            'help_pages' => ['Settings.Libraries' => ['label' => 'Settings → Libraries']],
            'dialogs' => ['library-path' => ['label' => 'Add Library Path']],
            'subjects' => ['scan-kinds' => ['label' => 'Which scan to run']],
            'tasks'   => ['aaaa0001' => ['label' => 'Find Things', 'description' => '']],
        ]);
        $root  = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "## Add its folders\n\n## Café mode\n", "help:\n  - dialog:library-path#add-its-folders\n  - page:Settings.Libraries#gone\n  - dialog:no-such-dialog\n  - setting:library_read_only\n  - subject:scan-kinds#add-its-folders\n  - subject:no-such-subject\n  - page:Tasks\n  - task:aaaa0001#add-its-folders\n  - task:ffff9999\n  - subject:scan-kinds#café-mode\n"),
            'guides/g/b.md'      => self::page('B', 2, '', "help: dialog:library-path\n"),
            'api/a/_group.md'    => self::group('A', 1),
            'api/a/c.md'         => self::page('C', 1, '', "help: page:Settings.Libraries\n"),
            'manual/m/_group.md' => self::group('M', 1),
            'manual/m/d.md'      => self::page('D', 1, '', "help: [1]\n"),
        ]);

        self::assertSame([
            'manual/m/d.md has a help value that is not text or a list of text',
            'guides/g/a.md claims page:Settings.Libraries#gone, and the page has no heading #gone',
            'guides/g/a.md claims the help topic dialog:no-such-dialog, which Tabularr does not have',
            'guides/g/a.md claims the help topic setting:library_read_only, which is not page:<id>, dialog:<id>, subject:<id> or task:<key>',
            'guides/g/a.md claims the help topic subject:no-such-subject, which Tabularr does not have',
            'guides/g/a.md claims the help topic page:Tasks, and that page has no help of its own',
            'guides/g/a.md claims the help topic task:ffff9999, which Tabularr does not have',
            'guides/g/a.md claims the help topic subject:scan-kinds#café-mode, which Tabularr cannot read, because an id or an anchor takes ASCII letters, digits, dashes and underscores, and an id also dots',
            'guides/g/b.md claims the help topic dialog:library-path, which guides/g/a.md already claims',
            'api/a/c.md has a help header, and only a guide or a manual page opens as help',
        ], $this->contentChecker($root, $names)->check());
    }

    public function testAUiNameMustBeOneTheAppShowsAndAReferenceIsNotWrapped(): void
    {
        $names = new AppNames(['pages' => ['Settings.General' => ['label' => 'Settings → General']]]);
        $root  = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "Choose *Run Task…*, *Run   Task* and *General*, then *Run Tusk* and *{page:Settings.General}*.\n"),
        ]);

        self::assertSame([
            'guides/g/a.md names *Run Tusk*, which no label, title or option in Tabularr reads',
            'guides/g/a.md wraps {page:Settings.General} in *, and a reference reads as a UI name already',
        ], $this->contentChecker($root, $names, ['Run Task'])->check());
    }

    /**
     * A setting renamed in the app fails the page that names it by its old name or its old
     * key, and the page that names it by a reference follows the new name.
     */
    public function testARenamedSettingFailsEveryPageThatNamesIt(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md'  => self::group('G', 1),
            'guides/g/name.md'    => self::page('Name', 1, "Switch *Library Access* to *Read and Write*.\n"),
            'guides/g/key.md'     => self::page('Key', 2, "Switch {setting:library_read_only} to *Read and Write*.\n"),
        ]);
        $before = new AppNames(['settings' => ['library_read_only' => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => '']]]);
        $label  = new AppNames(['settings' => ['library_read_only' => ['label' => 'File Access', 'page' => 'Settings.General', 'description' => '']]]);
        $key    = new AppNames(['settings' => ['library_writes' => ['label' => 'Library Access', 'page' => 'Settings.General', 'description' => '']]]);

        self::assertSame([], $this->contentChecker($root, $before, ['Read and Write'])->check());
        self::assertSame(
            ['guides/g/name.md names *Library Access*, which no label, title or option in Tabularr reads'],
            $this->contentChecker($root, $label, ['Read and Write'])->check(),
        );
        self::assertSame(
            ['guides/g/key.md names {setting:library_read_only}, which Tabularr does not have'],
            $this->contentChecker($root, $key, ['Read and Write'])->check(),
        );
        self::assertSame(['setting:library_read_only'], $label->changedIds($before));
        self::assertSame(['setting:library_read_only', 'setting:library_writes'], $key->changedIds($before));
    }

    public function testTheMenuOrdersGroupsAndPagesByTheirHeaders(): void
    {
        $root = $this->writeSite([
            'guides/later/_group.md'  => self::group('Later', 2),
            'guides/later/b.md'       => self::page('B', 2),
            'guides/later/a.md'       => self::page('A', 1),
            'guides/first/_group.md'  => self::group('First', 1),
            'guides/first/start.md'   => self::page('Start', 5),
            'manual/empty/_group.md'  => self::group('Empty', 1),
        ]);

        $menu = Menu::fromArray((new ContentScanner($root . '/content'))->scan()['menu']);

        self::assertSame(['first', 'later'], array_map(static fn($g) => $g->slug, $menu->groups('guides')));
        self::assertSame(
            ['/guides/first/start', '/guides/later/a', '/guides/later/b'],
            array_map(static fn($p) => $p->url(), $menu->pages('guides')),
        );
        self::assertSame([], $menu->pages('manual'));
        [$previous, $next] = $menu->neighbors($menu->pages('guides')[1]);
        self::assertSame(['Start', 'B'], [$previous?->title, $next?->title]);
    }

    public function testAnUnknownKeyAMissingKeyAndABadTypeAreRefused(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/extra.md'  => self::page('Extra', 1, '', "author: someone\n"),
            'guides/g/short.md'  => "---\ntitle: Short\norder: 2\n---\n",
            'guides/g/typed.md'  => "---\ntitle: Typed\ndescription: D.\norder: three\nsteps: yes\n---\n",
        ]);

        $problems = $this->check($root);

        self::assertContains('guides/g/extra.md has the unknown header key "author"', $problems);
        self::assertContains('guides/g/short.md is missing the header key "description"', $problems);
        self::assertContains('guides/g/typed.md has an order that is not an integer', $problems);
        self::assertContains('guides/g/typed.md has a steps value that is not true or false', $problems);
    }

    public function testABadStartPlaceAGroupIconOfOtherShapeAndATakenStartPlaceAreRefused(): void
    {
        $root = $this->writeSite([
            'guides/f/_group.md' => "---\ntitle: F\norder: 2\ndescription: The f pages.\nicon: Not An Icon\n---\n",
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/zero.md'   => self::page('Zero', 1, '', "start: 0\n"),
            'guides/g/one.md'    => self::page('One', 2, '', "start: 1\n"),
            'guides/g/also.md'   => self::page('Also', 3, '', "start: 1\n"),
        ]);

        $problems = $this->check($root);

        self::assertContains('guides/f/_group.md has an icon that is not lowercase words joined by hyphens', $problems);
        self::assertContains('guides/g/zero.md has a start value that is not a whole number from 1', $problems);
        self::assertContains('guides/g/one.md has start 1, which guides/g/also.md already has', $problems);
    }

    public function testTheScanHoldsEachGroupsLineAndIconAndEachStartPlaceInOrder(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => "---\ntitle: G\norder: 1\ndescription: The g pages.\nicon: libraries-page\n---\n",
            'guides/g/a.md'      => self::page('A', 1, '', "start: 2\n"),
            'guides/g/b.md'      => self::page('B', 2, '', "start: 1\n"),
            'guides/g/c.md'      => self::page('C', 3),
        ]);

        $scan = (new ContentScanner($root . '/content'))->scan();

        self::assertSame(['description' => 'The g pages.', 'icon' => 'libraries-page', 'category' => ''], $scan['groups']['guides/g']);
        self::assertSame(['guides/g/b.md' => 1, 'guides/g/a.md' => 2], $scan['start']);
    }

    public function testADuplicateOrderInAGroupIsRefused(): void
    {
        $root = $this->writeSite([
            'manual/g/_group.md' => self::group('G', 1),
            'manual/g/a.md'      => self::page('A', 3),
            'manual/g/b.md'      => self::page('B', 3),
            'manual/h/_group.md' => self::group('H', 1),
        ]);

        $problems = $this->check($root);

        self::assertContains('manual/g/b.md has order 3, which manual/g/a.md already has', $problems);
        self::assertContains('manual/h/_group.md has order 1, which the group g already has', $problems);
    }

    /**
     * A page's `moved_from` names the addresses it had before, so each must have the shape of a
     * page's or a group's address, no page or group may have it now, and only one page may name it.
     */
    public function testAMovedAddressMustBeAFreeAddressThatOnePageNames(): void
    {
        $root = $this->writeSite([
            'manual/g/_group.md' => self::group('G', 1),
            'manual/g/a.md'      => self::page('A', 1, '', "moved_from:\n  - /manual/g/old\n  - /manual/g/b\n  - /manual/g\n  - /guides/h/older\n"),
            'manual/g/b.md'      => self::page('B', 2, '', "moved_from: /manual/g/old\n"),
            'manual/g/c.md'      => self::page('C', 3, '', "moved_from: manual/g/Old Name\n"),
            'manual/g/d.md'      => self::page('D', 4, '', "moved_from: /changelog/old\n"),
        ]);

        $moved = array_values(array_filter($this->check($root), static fn(string $problem): bool => str_contains($problem, 'moved')));

        self::assertSame([
            'manual/g/c.md has a moved_from value that is not a list of old page addresses, such as /manual/group/page',
            'manual/g/d.md has a moved_from value that is not a list of old page addresses, such as /manual/group/page',
            'manual/g/a.md was moved from /manual/g/b, which is the address of manual/g/b.md now',
            'manual/g/a.md was moved from /manual/g, which is the address of manual/g/_group.md now',
            'manual/g/b.md was moved from /manual/g/old, which manual/g/a.md was moved from too',
        ], $moved);
    }

    public function testAPageInAFolderWithNoGroupFileIsRefused(): void
    {
        $root = $this->writeSite(['guides/orphans/lost.md' => self::page('Lost', 1)]);

        self::assertSame(['guides/orphans/lost.md is in a folder with no _group.md'], $this->check($root));
    }

    public function testABrokenLinkAndAMissingAnchorAreRefused(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "## Here\n\n[gone](missing.md) [there](b.md#nowhere) [self](#here) [odd](notes.txt)\n"),
            'guides/g/b.md'      => self::page('B', 2, "## Somewhere\n\n[back](a.md#here)\n"),
        ]);

        self::assertSame([
            'guides/g/a.md links to missing.md, which is not a page',
            'guides/g/a.md links to notes.txt, which is neither a page nor an address',
            'guides/g/a.md links to #nowhere in guides/g/b.md, which has no such heading',
        ], $this->check($root));
    }

    public function testEveryLinkBetweenTheSitesPagesLands(): void
    {
        $data    = SiteData::load(self::SITE);
        $checker = new LinkChecker(new SiteApp(self::SITE, $data), $data);

        self::assertSame([], $checker->check());
        self::assertGreaterThan(1000, $checker->followed, 'Too few links were followed to have read the pages.');
    }

    public function testALinkByAddressToNoPageOrNoIdIsRefused(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "## One

[op](/api/jobs/lanuch-job) [page](/guides/g/a#gone) [fine](/guides/g/a#one) [host](//files.example/x)
"),
        ]);
        foreach (glob(self::SITE . '/templates/*.php') ?: [] as $template) {
            $this->writeFile($root . '/templates/' . basename($template), (string) file_get_contents($template));
        }
        $data     = SiteData::load($root);
        $problems = (new LinkChecker(new SiteApp($root, $data), $data))->check();

        self::assertContains('/guides/g/a links to /api/jobs/lanuch-job, which is not a page', $problems);
        self::assertContains('/guides/g/a links to /guides/g/a#gone, which has no such id', $problems);
        self::assertNotContains('/guides/g/a links to /guides/g/a#one, which has no such id', $problems);
        self::assertContains('guides/g/a.md links to //files.example/x, which is neither a page nor an address', $this->check($root));
    }

    public function testSyntaxTheSiteDoesNotHaveIsRefused(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "# Title again\n\n> [!TIP]\n> Tip.\n\n![x](https://example.com/x.png)\n\nText ![y](shot:y) inline.\n"),
            'guides/g/b.md'      => self::page('B', 2, "No headings.\n", "steps: true\n"),
        ]);

        self::assertSame([
            'guides/g/a.md uses a level 1 heading, "Title again", and the page title is the only one',
            'guides/g/a.md uses the alert [!TIP], and the site has NOTE and CAUTION',
            'guides/g/a.md shows the image https://example.com/x.png, and a page shows screenshots only, as shot:name',
            'guides/g/a.md has the shot "shot:y" inside other text or with a bad name',
            'guides/g/b.md sets steps: true and has no ## heading to number',
        ], $this->check($root));
    }

    /**
     * A code block's mark that reads two ways is a problem of the file's own line, the header
     * counted, in a fence, a fold or an indented block alike.
     */
    public function testAnAmbiguousPlaceholderMarkNamesTheFileAndLine(): void
    {
        $body = "Text.\n\n```console\n\$ ls [[/srv/media]]\n\$ [[ -f x ]] && echo y\n```\n\n"
            . "<!-- fold Why? -->\n\n```python\nprint(a[b[0]])\n```\n\n<!-- /fold -->\n\n    indented [[x\n";
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, $body),
        ]);

        $problems = array_values(array_filter($this->check($root), static fn(string $p): bool => str_contains($p, '[[') || str_contains($p, ']]')));

        self::assertCount(3, $problems, implode("\n", $problems));
        self::assertStringStartsWith('guides/g/a.md line 12 follows [[ with a space', $problems[0]);
        self::assertStringStartsWith('guides/g/a.md line 18 closes ]] with no [[ before it', $problems[1]);
        self::assertStringStartsWith('guides/g/a.md line 23 opens [[ and does not close it', $problems[2]);
    }

    private function writeFile(string $file, string $contents): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $contents);
    }

    /**
     * @return list<string>
     */
    private function check(string $root): array
    {
        return $this->contentChecker($root)->check();
    }
}
