<?php

declare(strict_types=1);

namespace Site\Content;

use Site\Api\ApiBuilder;
use Site\Api\ApiReference;
use Site\Api\ConditionKeys;
use Site\Data\SiteData;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Menu\Menu;
use Site\Menu\MenuPage;

/**
 * Checks every page of the content folder: its header, its covers, its syntax, every name
 * and every link it holds, and each placeholder mark of its code blocks and of the API
 * reference's samples.
 *
 * `SitePagesTest` runs it over the real content, and the release builder refuses a tree it
 * finds a problem in.
 */
final readonly class ContentChecker
{
    /** The sections whose pages must say what they cover. */
    public const array COVERED_SECTIONS = ['guides', 'manual'];

    /**
     * A `help` header entry: a page, a dialog or a subject id, or a task key, and an optional
     * heading anchor.
     *
     * It is the app's `HelpTopic::PATTERN`, which `HelpPanelTest` holds equal, because an entry
     * the app cannot read draws no button. An anchor outside ASCII is refused for that reason.
     */
    public const string HELP_TOPIC = '/^(page|dialog|subject|task):([A-Za-z0-9][A-Za-z0-9._-]*)(?:#([A-Za-z0-9_-]+))?$/';

    public function __construct(
        private string $contentDir,
        private string $shotDir,
        private AppNames $names,
        private UiNames $uiNames,
        private Covers $covers,
        private ?TaskCatalog $tasks = null,
        private ?ConditionKeys $conditions = null,
        private ?ApiReference $api = null,
        private string $apiSource = '',
    ) {}

    /**
     * The checker of the site in the repository, with the names file and the app's sources.
     */
    public static function forSite(string $siteRoot): self
    {
        $repository = dirname($siteRoot);
        $names      = AppNames::fromFile($siteRoot . '/' . AppNames::FILE);
        $spec       = SiteData::specFile($siteRoot);
        $source     = $repository . '/' . PlaceholderMarks::SPEC_SOURCE;

        return new self(
            $siteRoot . '/content',
            $siteRoot . '/public/shots',
            $names,
            UiNames::fromRepository($repository, $names),
            Covers::forRepository($repository, $names),
            TaskCatalog::fromFile($siteRoot . '/' . TaskCatalog::FILE),
            SiteData::conditionsFile($siteRoot),
            new ApiReference(ApiBuilder::build(is_file($spec) ? (string) file_get_contents($spec) : '{}')),
            is_file($source) ? (string) file_get_contents($source) : '',
        );
    }

    /**
     * A page with text that waits for the package repository is checked as it reads before the
     * repository is live and as it reads after it.
     *
     * @return list<string> One line per problem, each naming its file.
     */
    public function check(): array
    {
        $scanner  = new ContentScanner($this->contentDir, false);
        $scan     = $scanner->scan();
        $menu     = Menu::fromArray($scan['menu']);
        $pages    = [...$menu->allPages(), ...$menu->groupPages()];
        $problems = [...$scan['problems'], ...$this->coversProblems($scan['covers'])];
        $held     = [];
        foreach ($pages as $page) {
            foreach (RepositoryText::problems($scanner->source($page->file)) as $problem) {
                $problems[] = $page->file . ' ' . $problem;
            }
            if (str_contains($scanner->source($page->file), RepositoryText::OPEN)) {
                $held[] = $page;
            }
        }

        $before   = $this->checkPages($pages, $menu, $scan['covers'], $scanner);
        $after    = $this->checkPages($held, $menu, $scan['covers'], new ContentScanner($this->contentDir, true));
        $others   = array_filter($before['anchors'], static fn(array $anchor): bool => !isset($after['ids'][$anchor[0]]));
        $problems = [
            ...$problems,
            ...$before['problems'],
            ...$after['problems'],
            ...self::anchorProblems($before['anchors'], $before['ids']),
            ...self::anchorProblems([...$others, ...$after['anchors']], [...$before['ids'], ...$after['ids']]),
            ...($this->api === null ? [] : PlaceholderMarks::apiProblems($this->api, $this->apiSource)),
            ...$this->helpProblems($scan['help'], $before['ids']),
            ...$this->helpProblems($scan['help'], [...$before['ids'], ...$after['ids']]),
        ];

        return array_values(array_unique($problems));
    }

    /**
     * @param list<MenuPage> $pages
     * @param array<string, list<string>> $covers Each page's covers header, by its file.
     * @return array{problems: list<string>, ids: array<string, list<string>>, anchors: list<array{string, string, string}>}
     */
    private function checkPages(array $pages, Menu $menu, array $covers, ContentScanner $scanner): array
    {
        $render   = new MarkdownRenderer($scanner, $menu, MarkdownPorts::site($this->shotDir, $this->names), null, $this->uiNames, $this->tasks, $this->conditions);
        $problems = [];
        $ids      = [];
        $anchors  = [];
        foreach ($pages as $page) {
            $rendered = $render->render($page);
            $problems = [...$problems, ...PlaceholderMarks::pageProblems($page->file, $scanner->body($page->file), $scanner->bodyLine($page->file))];
            foreach ($rendered->problems as $problem) {
                $problems[] = $page->file . ' ' . $problem;
            }
            foreach (self::plainButtons($rendered->bodyHtml, $this->names) as $name) {
                $problems[] = sprintf('%s draws *%s* plain, and Tabularr draws it as a button', $page->file, $name);
            }
            foreach ($page->buttons as $name) {
                if (!$this->names->isEitherButton($name)) {
                    $problems[] = sprintf('%s names %s in its buttons header, which is not a name Tabularr gives a button and another control', $page->file, $name);
                }
            }
            foreach ($rendered->taskKeys as $key) {
                if (!in_array('task:' . $key, $covers[$page->file] ?? [], true)) {
                    $problems[] = sprintf('%s places a block of task:%s, and its covers header does not name task:%s', $page->file, $key, $key);
                }
            }
            $ids[$page->file] = $rendered->ids;
            foreach ($rendered->anchors as $anchor) {
                $anchors[] = [$page->file, $anchor['file'], $anchor['anchor']];
            }
        }

        return ['problems' => $problems, 'ids' => $ids, 'anchors' => $anchors];
    }

    /**
     * Each UI name a rendered page draws plain outside its headings while the names file says the
     * app draws it as a button, so a name the reader looks for as a button always looks like one.
     *
     * @return list<string>
     */
    public static function plainButtons(string $html, AppNames $names): array
    {
        $document = new \DOMDocument();
        if (trim($html) === '' || !@$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NONET)) {
            return [];
        }

        $plain = [];
        foreach ((new \DOMXPath($document))->query('//span[@class="ui-name"][not(ancestor::h1 or ancestor::h2 or ancestor::h3 or ancestor::h4 or ancestor::h5 or ancestor::h6)]') ?: [] as $span) {
            $name = UiNames::normalize((string) $span->nodeValue);
            if ($names->uiNameKind($name) === UiNameKind::Button) {
                $plain[] = $name;
            }
        }

        return array_values(array_unique($plain));
    }

    /**
     * @param array<int, array{string, string, string}> $anchors Each link to a heading: the page it is on, the page it opens, and the heading.
     * @param array<string, list<string>> $ids Each page's heading ids, by its file.
     * @return list<string>
     */
    private static function anchorProblems(array $anchors, array $ids): array
    {
        $problems = [];
        foreach ($anchors as [$from, $file, $anchor]) {
            if (!in_array($anchor, $ids[$file] ?? [], true)) {
                $problems[] = sprintf('%s links to #%s in %s, which has no such heading', $from, $anchor, $file);
            }
        }

        return $problems;
    }

    /**
     * Every `help` entry names a page, a dialog, a subject or a task of the app, an anchor its
     * own page has, and a topic no other page claims. Only a guide or a manual page opens as
     * help in the app.
     *
     * @param array<string, list<string>> $help Each page's help header, by its file.
     * @param array<string, list<string>> $ids Each page's heading ids, by its file.
     * @return list<string>
     */
    private function helpProblems(array $help, array $ids): array
    {
        $problems = [];
        $claimed  = [];
        foreach ($help as $file => $entries) {
            if (!in_array(explode('/', $file)[0], self::COVERED_SECTIONS, true)) {
                $problems[] = $file . ' has a help header, and only a guide or a manual page opens as help';
                continue;
            }
            foreach ($entries as $entry) {
                if (preg_match(self::HELP_TOPIC, $entry, $match) !== 1) {
                    $problems[] = $file . ' claims the help topic ' . $entry . (preg_match('/^(page|dialog|subject|task):/', $entry) === 1
                        ? ', which Tabularr cannot read, because an id or an anchor takes ASCII letters, digits, dashes and underscores, and an id also dots'
                        : ', which is not page:<id>, dialog:<id>, subject:<id> or task:<key>');
                    continue;
                }
                if ($match[1] === 'page' && $this->names->label('page', $match[2]) !== null && $this->names->helpPageLabel($match[2]) === null) {
                    $problems[] = $file . ' claims the help topic ' . $entry . ', and that page has no help of its own';
                    continue;
                }
                $known = match ($match[1]) {
                    'page'   => $this->names->helpPageLabel($match[2]),
                    'dialog' => $this->names->dialogLabel($match[2]),
                    'task'   => $this->names->label('task', $match[2]),
                    default  => $this->names->subjectLabel($match[2]),
                };
                if ($known === null) {
                    $problems[] = $file . ' claims the help topic ' . $entry . ', which Tabularr does not have';
                    continue;
                }
                $anchor = $match[3] ?? '';
                if ($anchor !== '' && !in_array($anchor, $ids[$file] ?? [], true)) {
                    $problems[] = sprintf('%s claims %s, and the page has no heading #%s', $file, $entry, $anchor);
                }
                $topic = $match[1] . ':' . $match[2];
                if (isset($claimed[$topic])) {
                    $problems[] = sprintf('%s claims the help topic %s, which %s already claims', $file, $topic, $claimed[$topic]);
                    continue;
                }
                $claimed[$topic] = $file;
            }
        }

        return $problems;
    }

    /**
     * A guide or a manual page lists what it covers, and every entry names something real.
     *
     * @param array<string, list<string>> $covers
     * @return list<string>
     */
    private function coversProblems(array $covers): array
    {
        $problems = [];
        foreach ($covers as $file => $entries) {
            if ($entries === [] && in_array(explode('/', $file)[0], self::COVERED_SECTIONS, true)) {
                $problems[] = $file . ' has no covers header, which a guide or a manual page needs';
            }
            foreach ($entries as $entry) {
                $problem = $this->covers->problem($entry);
                if ($problem !== null) {
                    $problems[] = $file . ' covers ' . $entry . ', ' . $problem;
                }
            }
        }

        return $problems;
    }
}
