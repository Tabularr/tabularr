<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionChange;
use App\Web\Presenters\MatchesArea;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\TestCase;
use Tests\Support\Prose\EchoedCallTexts;
use Tests\Support\Prose\JoinedTexts;
use Tests\Support\Prose\MarkupText;
use Tests\Support\Prose\MarkupTexts;
use Tests\Support\Prose\UiNameList;
use Tests\Support\Prose\UnmarkedNames;
use Tests\Support\ReadsFolders;

/**
 * Every short text a person reads that can show markup sets each name of `UiNameList` in
 * semibold with `option-name`, as CODING_STANDARDS "Prose — text the user reads" asks, so a
 * rewrite of a text cannot drop a mark. A long text and a step of a step list mark only the names
 * a person must find or type, which the author chooses, so the test asks no mark of them.
 *
 * `UiNameList` builds the names from the code, `MarkupTexts` reads the texts, and
 * `UnmarkedNames` finds a name without its mark. A name that is a plain word in one sentence
 * is allowed by an entry of `data/ui-name-exceptions.php`, which gives the sentence and why.
 */
#[ReadsFolders('src/Web', 'src/Web/Views', 'web/assets/js/app')]
final class UiNamesAreMarkedTest extends TestCase
{
    private const string REPOSITORY = __DIR__ . '/../../../..';

    private const string EXCEPTIONS = __DIR__ . '/data/ui-name-exceptions.php';

    /**
     * The texts written as plain text outside the views that still name a control without its mark,
     * by file, which the list may only lose, as each is written with its names between asterisks.
     */
    private const string NOT_YET_MARKED = __DIR__ . '/data/ui-names-not-yet-marked.php';

    /**
     * The plain texts outside the views that name a control as a plain word, such as a title, a
     * label, or a word of a log line that is no control, each with the sentence and why.
     */
    private const string PLAIN_EXCEPTIONS = __DIR__ . '/data/ui-name-plain-exceptions.php';

    private const string JOINED_EXCEPTIONS = __DIR__ . '/data/ui-name-joined-exceptions.php';

    public function testEveryNameInATextThatCanShowMarkupIsMarked(): void
    {
        $unmarked = new UnmarkedNames(UiNameList::fromRepository(self::REPOSITORY), self::exceptions());
        $findings = [];
        foreach (MarkupTexts::fromRepository(self::REPOSITORY) as $text) {
            foreach ($unmarked->in($text) as $finding) {
                $findings[] = $text->file . ':' . $finding['line'] . ' names ' . $finding['name'] . ' without its mark: ' . $finding['text'];
            }
        }

        self::assertSame([], $findings, 'Write each name through OptionName::html() in PHP, optionNameHtml() in a script, or as *Name* in a help page. A name that is a plain word in its sentence goes into tests/Unit/Web/Views/data/ui-name-exceptions.php with the sentence and why.');

        $unused = array_map(
            static fn(array $exception): string => implode(', ', (array) $exception['name']) . ': ' . ($exception['sentence'] ?? $exception['page'] ?? ''),
            $unmarked->unusedExceptions(),
        );
        self::assertSame([], $unused, 'These exceptions allow a name in no text any more, so remove them.');
    }

    /**
     * A text written as plain text outside the views, such as a tool's line on Settings → Media Tools,
     * a task's reason for a file, a health issue, or an Events message, carries each name of the list
     * in a `NameMark`, which it writes as `*Name*`, and the page draws the mark as it draws a view's.
     * A text the sweep has not reached yet is listed in `data/ui-names-not-yet-marked.php`, and the
     * list may only lose texts.
     */
    public function testEveryNameInATextWrittenOutsideTheViewsIsMarked(): void
    {
        $unmarked = new UnmarkedNames(UiNameList::fromRepository(self::REPOSITORY), self::plainExceptions());
        /** @var array<string, list<string>> $waiting */
        $waiting = require self::NOT_YET_MARKED;
        $findings = [];
        $reached = [];
        foreach (MarkupTexts::plainFromRepository(self::REPOSITORY) as $text) {
            $found = $unmarked->in($text);
            if ($found === []) {
                continue;
            }
            if (in_array($text->plain(), $waiting[$text->file] ?? [], true)) {
                $reached[$text->file][$text->plain()] = true;
                continue;
            }
            foreach ($found as $finding) {
                $findings[] = $text->file . ':' . $finding['line'] . ' names ' . $finding['name'] . ' without its mark: ' . $finding['text'];
            }
        }

        self::assertSame([], $findings, 'Write each name between asterisks, as *Name*, or through NameMark::of(), and draw the text with OptionName::marked() in a view or markedHtml() in a script.');
        $stale = [];
        foreach ($waiting as $file => $listed) {
            foreach ($listed as $listedText) {
                if (!isset($reached[$file][$listedText])) {
                    $stale[] = $file . ': ' . $listedText;
                }
            }
        }
        self::assertSame([], $stale, 'These texts mark their names now, or are gone, so remove them from tests/Unit/Web/Views/data/ui-names-not-yet-marked.php.');

        $unused = array_map(
            static fn(array $exception): string => implode(', ', (array) $exception['name']) . ': ' . ($exception['sentence'] ?? ''),
            $unmarked->unusedExceptions(),
        );
        self::assertSame([], $unused, 'These exceptions allow a name in no plain text any more, so remove them from tests/Unit/Web/Views/data/ui-name-plain-exceptions.php.');
    }

    /**
     * A text that a file joins from pieces with `.`, such as a literal and a constant, is read
     * whole, so a name a constant brings into the sentence, or one a piece holds that is no sentence
     * of its own, is marked where the sentence is written. `ToolAvailability::FIX_HINT` joined
     * "Set its location under " to the path of Settings → Media Tools, and a run's row on the
     * Tasks page showed the path in plain weight.
     */
    public function testEveryNameInATextJoinedFromPiecesIsMarked(): void
    {
        $list = UiNameList::fromRepository(self::REPOSITORY);
        $unmarked = new UnmarkedNames($list, [...self::plainExceptions(), ...self::joinedExceptions()]);
        $findings = [];
        foreach (JoinedTexts::fromRepository(self::REPOSITORY, $list) as $joined) {
            foreach (JoinedTexts::findings($joined, $unmarked) as $finding) {
                $findings[] = $joined['text']->file . ':' . $finding['line'] . ' names ' . $finding['name'] . ' without its mark: ' . $finding['text'];
            }
        }

        self::assertSame([], $findings, 'Write a name a constant brings as NameMark::of(Constant) at run time, or between NameMark::OPEN and NameMark::CLOSE in a constant, and a name in a literal between asterisks.');
        $unused = array_map(
            static fn(array $exception): string => implode(', ', (array) $exception['name']) . ': ' . ($exception['sentence'] ?? ''),
            array_values(array_filter(
                $unmarked->unusedExceptions(),
                static fn(array $exception): bool => in_array($exception, self::joinedExceptions(), true),
            )),
        );
        self::assertSame([], $unused, 'These exceptions allow a name in no joined text any more, so remove them from tests/Unit/Web/Views/data/ui-name-joined-exceptions.php.');
    }

    /**
     * A name in its mark needs no asterisks around it, because `NameMark::fromStars()` turns only
     * a pair of asterisks around words into a mark, so asterisks around a mark stay in the text and
     * a person reads them.
     */
    public function testNoMarkedNameStandsBetweenAsterisks(): void
    {
        $findings = [];
        foreach (JoinedTexts::fromRepository(self::REPOSITORY, UiNameList::fromRepository(self::REPOSITORY)) as $joined) {
            array_push($findings, ...self::marksBetweenAsterisks($joined['text']));
        }

        self::assertSame([], $findings, 'Leave out the asterisks around a name that NameMark::of() or NameMark::OPEN and NameMark::CLOSE mark.');
    }

    /** A mark between asterisks is found, and asterisks around words alone are not. */
    public function testAMarkBetweenAsterisksIsFound(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Fixture;
            use App\Core\Utils\NameMark;
            use App\Core\Utils\SettingsPath;
            final class Hint
            {
                public const string TWICE = 'Its line on *' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . '* says how.';
                public const string ONCE = 'Its line on ' . NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' says how.';
                public function a(string $label): string { return NameMark::fromStars('Press *Install* beside *' . $label . '* on the page.'); }
            }
            PHP;
        $findings = [];
        foreach (JoinedTexts::ofSource('fixture.php', $source, UiNameList::fromRepository(self::REPOSITORY)) as $joined) {
            array_push($findings, ...self::marksBetweenAsterisks($joined['text']));
        }

        self::assertSame(['fixture.php:7 Its line on *Settings → Media Tools* says how.'], $findings);
    }

    /**
     * Each place a text sets asterisks right around a name it marks, with the text's words.
     *
     * @return list<string>
     */
    private static function marksBetweenAsterisks(MarkupText $text): array
    {
        if (!str_contains($text->text, '*' . MarkupText::MARK_OPEN) && !str_contains($text->text, MarkupText::MARK_CLOSE . '*')) {
            return [];
        }

        return [$text->file . ':' . $text->lineAt(0) . ' ' . str_replace([MarkupText::MARK_OPEN, MarkupText::MARK_CLOSE, "\u{00A0}"], ['', '', ' '], $text->text)];
    }

    /** A joined text is read whole, and a finding is one no reader of a single literal makes. */
    public function testAJoinedTextIsReadWholeAndFindsWhatNoLiteralShows(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Fixture;
            use App\Core\Utils\SettingsPath;
            final class Hint
            {
                private const string LABEL = 'Quick Select Mode';
                private const string LONG = 'Choose Fit Content here.';
                public const string FIX = 'Set its location under ' . SettingsPath::Tools->value . SettingsPath::LATER_ARROW . "Table\u{00A0}Options.";
                public function a(string $file): string { return $file . ' turns on ' . self::LABEL . ' now, and ' . self::LONG; }
                public function b(): string { return 'Open ' . \App\Core\Utils\NameMark::of(SettingsPath::Tools->value) . ' to set it.'; }
                public function c(): string { return 'Remove the path in ' . SettingsPath::Libraries->value . ' or purge it.'; }
            }
            PHP;
        $list = UiNameList::fromRepository(self::REPOSITORY);
        $unmarked = new UnmarkedNames($list);
        $names = [];
        foreach (JoinedTexts::ofSource('fixture.php', $source, $list) as $joined) {
            array_push($names, ...array_column(JoinedTexts::findings($joined, $unmarked), 'name'));
        }

        self::assertSame(['Settings → Media Tools → Table Options', 'Quick Select Mode', 'Settings → Libraries'], $names, 'The path a constant brings, with the section after it, a constant that is a name, and a page\'s path a sentence joins plain are found; a name inside another constant and a marked one are not.');
    }

    /** A plain text marks a name it writes between asterisks, and a name a sentence writes plain is found. */
    public function testAPlainTextMarksTheNamesItWritesBetweenAsterisks(): void
    {
        $source = <<<'PHP'
            <?php
            $a = 'Optional. Convert Dolby Vision Profile 7 to 8.1 needs it.';
            $b = 'Optional. *Convert Dolby Vision Profile 7 to 8.1* needs it.';
            $c = 'Press *Install* beside Tesseract on the Table Options menu.';
            PHP;

        self::assertSame(
            ['Convert Dolby Vision Profile 7 to 8.1', 'Table Options'],
            array_column($this->findingsIn(MarkupTexts::ofPlainLiterals('fixture.php', $source)), 'name'),
        );
    }

    /**
     * A word that a hyphen opens after a space is a switch of a command line, as -File is of
     * powershell.exe, so it is no name, while the same word in a sentence is still found.
     */
    public function testASwitchOfACommandLineIsNoName(): void
    {
        $source = <<<'PHP'
            <?php
            $a = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File "';
            $b = 'Choose a file on the File menu.';
            PHP;

        self::assertSame(['File'], array_column($this->findingsIn(MarkupTexts::ofPlainLiterals('fixture.php', $source)), 'name'));
    }

    /**
     * The guard reads a sentence a class builds where a view shows it as a sentence, so it must
     * know the class of every call a view echoes into a paragraph or a description. A view names
     * it by its imports and the types it gives its variables, which `EchoedCallTexts` follows.
     */
    public function testEveryCallAViewEchoesIntoASentenceNamesItsClass(): void
    {
        $calls = EchoedCallTexts::calls(<<<'VIEW'
            <?php
            use App\Web\Presenters\MatchesArea;
            use App\Connections\Registry\ConnectionChange;
            /** @var list<ConnectionChange> $changes */
            ?>
            <p class="pm-purpose"><?= MatchesArea::Titles->purposeHtml() ?></p>
            <?php foreach ($changes as $change): ?>
            <span class="setup-row__desc"><?= ViewEscape::escape($change->help()) ?></span>
            <span class="setup-row__label"><?= ViewEscape::escape($change->label()) ?></span>
            <?php endforeach; ?>
            <p><?= Badge::html('New') ?> <?= ViewEscape::escape($unknown->text()) ?></p>
            VIEW);

        self::assertSame(
            [[MatchesArea::class, 'purposeHtml'], [ConnectionChange::class, 'help'], [null, 'text']],
            array_map(static fn(array $call): array => [$call['class'], $call['method']], $calls),
            'A sentence echoed with its marks and a help line echoed escaped are read, a label and a badge are not, and an untyped variable has no class.',
        );
        self::assertSame([], EchoedCallTexts::fromRepository(self::REPOSITORY)->unresolved, 'Give each variable a @var tag that names its class, so the guard reads the sentence its method builds.');
    }

    /**
     * A sentence that names an area of Metadata Matches as a place, after "under" or "in", names
     * it as a link to the area, because the person can then go there with one click, as
     * MatchesArea::sentenceHtml() draws it. A name in bold, marked, or in plain text there is a
     * place the person has to find. A name followed by "section" is the Title Matching section of
     * a Settings page, which is no area, and a help page names an area in its own words.
     *
     * The texts of the views name a plain area in their markup, and the source of src/Web and of
     * the scripts names a bold or marked one, because the flat texts hold a link and a bold word
     * alike as one placeholder.
     */
    public function testAnAreaOfMetadataMatchesNamedAsAPlaceIsALink(): void
    {
        $pattern = self::areaPattern('(?:' . MarkupText::MARK_OPEN . ')?', '');
        $unlinked = [];
        foreach (MarkupTexts::fromRepository(self::REPOSITORY) as $text) {
            if ($text->kind === 'help page' || preg_match_all($pattern, $text->text, $hits, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($hits[0] as [$hit, $offset]) {
                $unlinked[] = $text->file . ':' . $text->lineAt($offset) . ' ' . str_replace([MarkupText::MARK_OPEN, MarkupText::MARK_CLOSE], '', $hit);
            }
        }
        $sources = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::REPOSITORY . '/src/Web', \FilesystemIterator::SKIP_DOTS));
        $scripts = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::REPOSITORY . '/web/assets/js/app', \FilesystemIterator::SKIP_DOTS));
        foreach ([$sources, $scripts] as $files) {
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['php', 'js'], true)) {
                    foreach (self::boldAreas((string) file_get_contents($file->getPathname())) as $line => $hit) {
                        $unlinked[] = substr($file->getPathname(), strlen(self::REPOSITORY) + 1) . ':' . $line . ' ' . $hit;
                    }
                }
            }
        }

        self::assertNotSame([], self::boldAreas("<p>It waits under <strong>Title Matching</strong>.</p>\n<p>Start in ' . OptionName::html('Compare Providers') . '.</p>"), 'The check finds a bold and a marked area.');
        self::assertSame([], self::boldAreas('<p>It waits under <a class="reference-link" href="/metadata-matches/titles">Title Matching</a>, in the <strong>Title Matching</strong> section.</p>'));
        self::assertSame([], $unlinked, 'Write the sentence through MatchesArea::sentenceHtml(), or the name through MatchesArea::linkHtml(), so the area is a link.');
    }

    /**
     * The areas a source names in bold or marked after "under" or "in", keyed by line.
     *
     * @return array<int, string>
     */
    private static function boldAreas(string $source): array
    {
        $found = [];
        $pattern = self::areaPattern('(?:<(?:strong|b)\b[^>]*>|\'\s*\.\s*OptionName::html\(\'|<\?=\s*OptionName::html\(\'|\$\{optionNameHtml\(["\'])', '');
        if (preg_match_all($pattern, $source, $hits, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($hits[0] as [$hit, $offset]) {
                $found[substr_count($source, "\n", 0, $offset) + 1] = $hit;
            }
        }

        return $found;
    }

    /** A pattern of an area's name after "under" or "in", with what may open the name, and not followed by "section". */
    private static function areaPattern(string $opens, string $closes): string
    {
        $names = implode('|', array_map(static fn(MatchesArea $area): string => preg_quote($area->label(), '/'), MatchesArea::cases()));

        return '/\b(?:under|in) ' . $opens . '(?:' . $names . ')' . $closes . '(?!\S*\s+section)/u';
    }

    /**
     * Two controls that show one name show it with the same capitals, so a text that names the
     * control matches what the person sees on each of them.
     */
    public function testEveryNameHasOneSpelling(): void
    {
        $spellings = [];
        foreach (array_keys(UiNameList::fromRepository(self::REPOSITORY)->names) as $name) {
            $spellings[mb_strtolower((string) $name)][] = (string) $name;
        }
        $twice = array_values(array_map(
            static fn(array $names): string => implode(' and ', $names),
            array_filter($spellings, static fn(array $names): bool => count($names) > 1),
        ));

        self::assertSame([], $twice, 'These names are shown with two spellings. Give every control that shows one of them the spelling in Title Case.');
    }

    /**
     * A mark stands apart from the words beside it, because a text joined from literals and
     * marks loses a space easily, and the page then shows "inMetadata Priority".
     */
    public function testNoMarkTouchesTheWordBesideIt(): void
    {
        $glued = [];
        foreach (MarkupTexts::fromRepository(self::REPOSITORY) as $text) {
            if (preg_match_all('/\p{L}' . MarkupText::MARK_OPEN . '|' . MarkupText::MARK_CLOSE . '\p{L}/u', $text->text, $hits, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($hits[0] as [, $offset]) {
                    $glued[] = $text->file . ':' . $text->lineAt($offset) . ' ' . str_replace([MarkupText::MARK_OPEN, MarkupText::MARK_CLOSE], ['[', ']'], substr($text->text, max(0, $offset - 30), 70));
                }
            }
        }

        self::assertSame([], $glued, 'Put a space between each mark and the word beside it.');
    }

    public function testEveryExceptionGivesItsNameItsSentenceAndWhy(): void
    {
        $list = UiNameList::fromRepository(self::REPOSITORY);
        $this->addToAssertionCount(1);
        foreach ([...self::exceptions(), ...self::plainExceptions(), ...self::joinedExceptions()] as $exception) {
            foreach ((array) $exception['name'] as $name) {
                self::assertTrue($list->has($name), $name . ' is no name of the list, so it needs no exception.');
                if (isset($exception['sentence'])) {
                    self::assertStringContainsString($name, $exception['sentence']);
                }
            }
            self::assertTrue(isset($exception['sentence']) !== isset($exception['page']), 'An exception gives its words or its page, and not both.');
            if (isset($exception['page'])) {
                self::assertFileExists(self::REPOSITORY . '/' . $exception['page']);
            }
            self::assertMatchesRegularExpression('/^\p{Lu}.*\.$/u', $exception['why'], 'Say why in a whole sentence.');
        }
    }

    public function testTheListReadsEachKindOfNameFromTheCode(): void
    {
        $list = UiNameList::fromRepository(self::REPOSITORY);

        foreach (array_keys(UiNameList::SOURCES) as $kind) {
            self::assertNotEmpty($list->kinds[$kind], $kind . ' gives no name.');
        }
        foreach (['Row Checkboxes', 'Quick Select Mode', 'Table Options', 'Auto', 'Fit Content', 'Scan & Update', 'On File Import', 'Media Table', 'Library Scan', 'Tracks to Keep', 'If None Match', 'Leave as Is'] as $name) {
            self::assertTrue($list->has($name), $name . ' is missing from the list.');
        }
        self::assertSame('Not installed', UiNameList::normalize('Not installed ·'), 'A separator after a status is no part of its name.');
        foreach (['Tabularr', 'Plex', 'Sonarr', 'TMDB', 'MediaInfo', 'Windows', 'URL', 'Copy the', 'Docker'] as $notAName) {
            self::assertFalse($list->has($notAName), $notAName . ' is no name of a control.');
        }
    }

    public function testEverySettingsRowTitleIsAName(): void
    {
        $list = UiNameList::fromRepository(self::REPOSITORY);
        $missing = [];
        foreach ((new SettingsSearchIndex(self::REPOSITORY . '/src/Web/Views'))->entries() as $entry) {
            // A row titled with a media tool's own name, such as Tesseract on Settings → Media Tools,
            // names another program, which the list holds apart from Tabularr's own names.
            if (UiNameList::isName(UiNameList::normalize($entry->label)) && !$list->has($entry->label) && !$list->isOtherName($entry->label)) {
                $missing[] = $entry->label;
            }
        }

        self::assertSame([], $missing);
    }

    public function testAViewNamingAControlWithoutItsMarkFails(): void
    {
        $view = <<<'PHP'
            <span class="settings-row-desc">Quick Select Mode in the Table Options menu of the
                Media Table shows the checkboxes, and columns set to Auto or Fit Content fit.</span>
            PHP;

        self::assertSame(
            ['Quick Select Mode', 'Table Options', 'Media Table', 'Auto', 'Fit Content'],
            array_column($this->findingsIn(MarkupTexts::ofView('fixture.php', $view)), 'name'),
        );
    }

    public function testAMarkedNameAndASentencesFirstWordPass(): void
    {
        $view = <<<'PHP'
            <p class="modal-form-desc"><?= OptionName::html('Quick Select Mode') ?> shows them,
                and <span class="option-name">Fit Content</span> fits. Auto is the default. "Off
                keeps it", the menu says, and <?= $count ?> files wait.</p>
            PHP;

        self::assertSame([], $this->findingsIn(MarkupTexts::ofView('fixture.php', $view)));
    }

    public function testANameInsideAButtonALinkOrALabelIsTheControlItself(): void
    {
        $view = <<<'PHP'
            <p>Choose <button class="btn">Save</button> or <a href="/x">Media Table</a>, and
                <label><input type="checkbox"> Quick Select Mode</label> stays.</p>
            <select><option>Fit Content</option></select>
            <div class="menu-heading">Table Options</div>
            <div><span class="tpb-subrow-label">Quick Select Mode</span> keeps every track.</div>
            <div>The file <span class="ns-name">Fit Content</span> arrived inside the video.</div>
            PHP;

        self::assertSame([], $this->findingsIn(MarkupTexts::ofView('fixture.php', $view)));
    }

    public function testAnEchoedSettingsPathNeedsTheMarkAndALinkedOneDoesNot(): void
    {
        $view = <<<'PHP'
            <p>Open <?= ViewEscape::escape(SettingsPath::Libraries->value) ?> or
                <?= AppLink::html(SettingsDestination::Libraries) ?> or
                <?= OptionName::html(SettingsPath::General->value) ?> to change it.</p>
            PHP;

        $findings = $this->findingsIn(MarkupTexts::ofView('fixture.php', $view));

        self::assertSame(['Settings → Libraries'], array_column($findings, 'name'));
        self::assertSame(1, $findings[0]['line']);
    }

    public function testANameJoinedToAnotherCapitalizedWordIsPartOfALongerName(): void
    {
        $view = '<p>Plex Media Server keeps the Media Server Zebra list, and Library Access is Read Only. Pick Fit Content. '
            . 'Choose Scan Library Access Files, open Users & Media Table, and Settings → Media Server → Sharing.</p><p>'
            . 'The line says "Fit Content is on", and the “Media Table” setting of another app stays, as Auto 5 does.</p>';

        self::assertSame(['Library Access', 'Read Only', 'Fit Content'], array_column($this->findingsIn(MarkupTexts::ofView('fixture.php', $view)), 'name'));
    }

    public function testASettingsSectionsDescriptionIsReadWithItsMarks(): void
    {
        $view = <<<'PHP'
            <?php
            $shellSections = [
                'defaults' => ['title' => 'Defaults', 'icon' => 'fa-table', 'description' => 'What the Media Table opens with, set on the ' . OptionName::html('Table Options') . ' menu.'],
                'status'   => ['title' => 'Status', 'icon' => 'fa-bell', 'description' => 'Which warnings appear on ' . SettingsPath::Status->value . '.'],
            ];
            $rows = ['x' => ['label' => 'Quick Select Mode', 'description' => 'Fit Content is plain here.']];
            PHP;

        $findings = $this->findingsIn(MarkupTexts::ofSectionDescriptions('fixture.php', $view));

        self::assertSame(['Media Table', 'Settings → Status'], array_column($findings, 'name'));
        self::assertSame([3, 4], array_column($findings, 'line'));
    }

    public function testAScriptsMarkupAndAPhpLiteralAreRead(): void
    {
        $script = <<<'JS'
            el.innerHTML = `Turn on ${optionNameHtml("Row Checkboxes")} or Quick Select Mode.`;
            const plain = "Quick Select Mode stays plain in a toast.";
            list.insertAdjacentHTML("beforeend", "<li>Pick Fit Content here.</li>");
            JS;
        $php = <<<'PHP'
            <?php
            $html = '<p>Open the Table Options menu.</p>';
            $text = 'Quick Select Mode, escaped later.';
            PHP;

        self::assertSame(['Quick Select Mode', 'Fit Content'], array_column($this->findingsIn(MarkupTexts::ofScript('fixture.js', $script)), 'name'));
        self::assertSame(['Table Options'], array_column($this->findingsIn(MarkupTexts::ofPhpLiterals('fixture.php', $php)), 'name'));
    }

    public function testAHelpPageMarksANameWithAsterisks(): void
    {
        $page = <<<'MD'
            ---
            title: Quick Select Mode
            ---

            # Quick Select Mode

            Turn on *Quick Select Mode* in the Table Options menu, and `Fit Content` stays code.

            | Option | Effect |
            |---|---|
            | *Auto* | Fits the Media Table. |
            MD;

        $findings = $this->findingsIn(MarkupTexts::ofHelpPage('fixture.md', $page));

        self::assertSame(['Table Options', 'Media Table'], array_column($findings, 'name'));
        self::assertSame([7, 11], array_column($findings, 'line'));
    }

    /**
     * A long text and the steps of a step list mark only the names a person must find or type, so
     * the guard accepts a plain name there, while a short text and any other list still mark every
     * name.
     */
    public function testALongTextAndAStepListMayLeaveANamePlain(): void
    {
        $long = 'Quick Select Mode shows a checkbox on every row, and the Table Options menu of the Media Table turns it on or off, '
            . 'so that a person who checks rows often keeps the checkboxes in view while columns set to Auto or Fit Content fit the rows.';
        $view = '<p class="settings-row-desc">' . $long . '</p>'
            . '<p class="settings-row-desc">Open the Table Options menu of the Media Table.</p>'
            . '<ol class="modal-steps"><li>Open the Table Options menu of the Media Table.</li></ol>'
            . '<ol class="metadata-priority-list"><li>Open the Table Options menu.</li></ol>';

        $findings = $this->findingsIn(MarkupTexts::ofView('fixture.php', $view));

        self::assertSame(['Table Options', 'Media Table', 'Table Options'], array_column($findings, 'name'));
        self::assertSame(
            ['Open the Table Options menu of the Media Table.', 'Open the Table Options menu of the Media Table.', 'Open the Table Options menu.'],
            array_column($findings, 'text'),
        );
    }

    public function testAnExceptionAllowsItsSentenceAndAnUnusedOneIsReported(): void
    {
        $unmarked = new UnmarkedNames(UiNameList::fromRepository(self::REPOSITORY), [
            ['name' => 'Auto', 'sentence' => 'The picker sets it to Auto by itself.', 'why' => 'Auto is the word, not the option.'],
            ['name' => 'Auto', 'sentence' => 'A sentence no text holds.', 'why' => 'It allows nothing.'],
        ]);
        $texts = MarkupTexts::ofView('fixture.php', '<p>The picker sets it to Auto by itself.</p><p>Choose Auto here.</p>');

        $findings = [];
        foreach ($texts as $text) {
            array_push($findings, ...$unmarked->in($text));
        }

        self::assertSame(['Choose Auto here.'], array_column($findings, 'text'));
        self::assertSame(['A sentence no text holds.'], array_column($unmarked->unusedExceptions(), 'sentence'));
    }

    public function testAPageExceptionAllowsItsNamesOnThatPageAlone(): void
    {
        $unmarked = new UnmarkedNames(UiNameList::fromRepository(self::REPOSITORY), [
            ['name' => ['Auto', 'Fit Content'], 'page' => 'site/content/guides/other-app.md', 'why' => 'The page names the other app\'s controls.'],
        ]);
        $text = "The other app sets Auto, and its Fit Content stays.\n";

        $onThePage = $unmarked->in(MarkupTexts::ofHelpPage('site/content/guides/other-app.md', $text)[0]);
        $elsewhere = $unmarked->in(MarkupTexts::ofHelpPage('site/content/guides/tabularr.md', $text)[0]);

        self::assertSame([], $onThePage);
        self::assertSame(['Auto', 'Fit Content'], array_column($elsewhere, 'name'));
        self::assertSame([], $unmarked->unusedExceptions());
    }

    /**
     * @param list<MarkupText> $texts
     * @return list<array{name: string, line: int, text: string}>
     */
    private function findingsIn(array $texts): array
    {
        $unmarked = new UnmarkedNames(UiNameList::fromRepository(self::REPOSITORY));
        $findings = [];
        foreach ($texts as $text) {
            array_push($findings, ...$unmarked->in($text));
        }

        return $findings;
    }

    /** @return list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> */
    private static function plainExceptions(): array
    {
        /** @var list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> $exceptions */
        $exceptions = require self::PLAIN_EXCEPTIONS;

        return $exceptions;
    }

    /** @return list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> */
    private static function joinedExceptions(): array
    {
        /** @var list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> $exceptions */
        $exceptions = require self::JOINED_EXCEPTIONS;

        return $exceptions;
    }

    /** @return list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> */
    private static function exceptions(): array
    {
        /** @var list<array{name: string|list<string>, sentence?: string, page?: string, why: string}> $exceptions */
        $exceptions = require self::EXCEPTIONS;

        return $exceptions;
    }
}
