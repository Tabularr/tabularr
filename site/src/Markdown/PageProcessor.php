<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Normalizer\SlugNormalizer;
use Site\Content\AppNames;
use Site\Content\UiNameKind;
use Site\Content\UiNames;
use Site\Markdown\Node\AppName;
use Site\Markdown\Node\Callout;
use Site\Markdown\Node\Caveat;
use Site\Markdown\Node\EarlierName;
use Site\Markdown\Node\Fold;
use Site\Markdown\Node\PageList;
use Site\Markdown\Node\Section;
use Site\Markdown\Node\Shot;
use Site\Markdown\Node\SpecBlock;
use Site\Markdown\Node\Step;
use Site\Markdown\Node\StepList;
use Site\Markdown\Node\TabPanel;
use Site\Markdown\Node\Tabs;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\Renderer\UiNameRenderer;
use Site\Menu\Menu;
use Site\Menu\MenuPage;

/**
 * Turns the parsed Markdown of one page into the site's own nodes, and records what it finds.
 *
 * It turns `{setting:key}` and its kin into the app's names, gives each heading an id from
 * its text, turns alerts into callouts and shots into figures, turns `<!-- api:NAME -->` into
 * a list of the API description, rewrites links to other pages' `.md` files and to site paths
 * into the addresses `PageLinks` gives, gathers `<!-- fold -->` into folds and `<!-- tabs -->`
 * into tabs, places the list of the pages under this one, and groups the page into sections,
 * numbering the steps of a `steps: true` page. Given the app's UI names, it checks every `*UI Name*` against them. It
 * marks the icon of a page or a task named first in a section, and what kind of control a
 * `*UI Name*` names. Each problem it meets goes into `RenderedPage::$problems`.
 */
final class PageProcessor
{
    private const string SHOT_NAME = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** One of the comments that make tabs, with a tab's label. */
    private const string TAB_MARKER = '~^<!--\s*(?:(tabs)|(/tabs)|tab\s+(.+?))\s*-->$~';

    /** One of the comments that make a fold, with the fold's label. */
    private const string FOLD_MARKER = '~^<!--\s*(/fold|fold(?:\s+.+?)?)\s*-->$~';

    /** What `foldMarker()` answers for the comment that closes a fold. */
    private const string FOLD_CLOSE = '/';

    /** A relative link to a Markdown file, with an optional anchor. */
    private const string PAGE_LINK = '~^([^:/?#][^:?#]*\.md)(?:#(.*))?$~';

    /** @var list<array{level: int, id: string, text: string}> */
    public array $toc = [];

    /** @var list<string> */
    public array $ids = [];

    /** @var list<array{file: string, anchor: string}> */
    public array $anchors = [];

    /** @var list<string> */
    public array $problems = [];

    /** @var list<string> The labels of the page's folds, as plain text. */
    public array $folds = [];

    /** @var list<string> */
    private array $foldIds = [];

    /**
     * @param string $file The page's path under the content folder.
     * @param UiNames|null $uiNames The names a `*UI Name*` may name, or null to check none.
     * @param PageFacts|null $facts What a list of pages shows beside each page, or null to place none.
     * @param list<MenuPage> $children The pages under this one.
     * @param list<string> $buttons The names the app gives a button and another control that the page means as the button.
     */
    public function __construct(
        private readonly string $file,
        private readonly bool $steps,
        private readonly Menu $menu,
        private readonly MarkdownPorts $ports,
        private readonly ?UiNames $uiNames = null,
        private readonly ?PageFacts $facts = null,
        private readonly array $children = [],
        private readonly array $buttons = [],
    ) {}

    public function __invoke(DocumentParsedEvent $event): void
    {
        $document = $event->getDocument();
        $this->references($document);
        $this->caveats($document);
        $this->uiNames($document);
        $this->marks($document);
        $this->headings($document);

        foreach ($this->nodes($document, BlockQuote::class) as $quote) {
            $this->callout($quote);
        }
        foreach ($this->nodes($document, Image::class) as $image) {
            $this->image($image);
        }
        foreach ($this->nodes($document, Link::class) as $link) {
            $this->link($link);
        }
        foreach ($this->nodes($document, HtmlBlock::class) as $html) {
            $this->specBlock($html);
            $this->pageList($html);
        }

        $this->folds($document);
        $this->tabs($document);
        $this->groupSections($document);
    }

    /**
     * Collects the nodes of one class first, because moving a node mid-walk loses the walker.
     *
     * @template T of Node
     * @param class-string<T> $class
     * @return list<T>
     */
    private function nodes(Document $document, string $class): array
    {
        $found  = [];
        $walker = $document->walker();
        while (($event = $walker->next()) !== null) {
            $node = $event->getNode();
            if ($event->isEntering() && $node instanceof $class) {
                $found[] = $node;
            }
        }

        return $found;
    }

    /**
     * Replaces each `{kind:key}` in the page's text with the name the app gives it.
     *
     * A code span is not text, so a reference written in backticks stays as written.
     */
    private function references(Document $document): void
    {
        foreach ($this->nodes($document, Text::class) as $text) {
            $literal = $text->getLiteral();
            if (preg_match_all(AppNames::REFERENCE, $literal, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }

            $offset = 0;
            foreach ($matches as $match) {
                [$whole, $at] = $match[0];
                $kind = $match[1][0];
                $key  = $match[2][0];
                $name = preg_match(AppNames::KEY, $key) === 1 ? $this->ports->references->label($kind, $key) : null;
                if ($name === null) {
                    $this->problems[] = 'names ' . $whole . ', which Tabularr does not have';
                    continue;
                }

                if ($at > $offset) {
                    $text->insertBefore(new Text(substr($literal, $offset, $at - $offset)));
                }
                $href = self::insideLink($text) ? null : $this->href($kind, $key);
                $text->insertBefore($kind === 'setting' && $this->ports->references->uiNameKind($name) === UiNameKind::Button
                    ? self::buttonName($name, $href)
                    : new AppName($kind . ':' . $key, $name, $href));
                $offset = $at + strlen($whole);
            }

            if ($offset === 0) {
                continue;
            }
            $rest = substr($literal, $offset);
            if ($rest === '') {
                $text->detach();
            } else {
                $text->setLiteral($rest);
            }
        }
    }

    /**
     * A setting that is a button, such as Empty Trash, as the `*UI Name*` of that button, which
     * draws it outlined, in a link to the setting when it has one.
     */
    private static function buttonName(string $name, ?string $href): Node
    {
        $button = new Emphasis('*');
        $button->appendChild(new Text($name));
        if ($href === null) {
            return $button;
        }
        // Named in full, because the write guard reads a bare `new Link` as PHP's link().
        $link = new \League\CommonMark\Extension\CommonMark\Node\Inline\Link($href);
        $link->appendChild($button);

        return $link;
    }

    /** Replaces each `{warning}` in the page's text with the warning icon. */
    private function caveats(Document $document): void
    {
        foreach ($this->nodes($document, Text::class) as $text) {
            $parts = explode('{warning}', $text->getLiteral());
            $last  = array_pop($parts);
            foreach ($parts as $part) {
                if ($part !== '') {
                    $text->insertBefore(new Text($part));
                }
                $text->insertBefore(new Caveat());
            }
            $text->setLiteral($last);
        }
    }

    /**
     * The address of a reference. A task links to its manual page, through the same links a
     * page link takes, so the website and the app's help each open their own copy. A task
     * named on its own page stays text.
     */
    private function href(string $kind, string $key): ?string
    {
        if ($kind !== 'task') {
            return $this->ports->references->href($kind, $key);
        }
        $page = $this->menu->findTask($key);

        return $page === null || $page->file === $this->file ? null : $this->ports->links->page($page, '');
    }

    /**
     * Marks what each name draws: the icon of a page or a task at its first mention in each `##`
     * section, and the kind of control a `*UI Name*` names.
     *
     * A reference in a heading or a link draws as plain text, because a heading reads as a title
     * and a link already looks like a link. A `*UI Name*` in a link still draws as the control it
     * names, so a button reads as a button wherever it stands, and one in a heading draws plain.
     * A setting has no icon of its own in the app, so it takes none.
     */
    private function marks(Document $document): void
    {
        $shown  = [];
        $walker = $document->walker();
        while (($event = $walker->next()) !== null) {
            $node = $event->getNode();
            if (!$event->isEntering()) {
                continue;
            }
            if ($node instanceof Heading && $node->getLevel() === 2) {
                $shown = [];
            }
            if ($node instanceof Emphasis && $node->getOpeningDelimiter() === '*' && !self::insideHeading($node)) {
                $name = StringContainerHelper::getChildText($node);
                $next = $node->next();
                $calledAButton = ($next instanceof Text && preg_match('/\A button\b/', $next->getLiteral()) === 1)
                    || in_array(UiNames::normalize($name), array_map(UiNames::normalize(...), $this->buttons), true);
                $kind = $this->ports->references->uiNameKind($name, $calledAButton);
                $node->data->set(UiNameRenderer::KIND, $kind);
                $glyph = $kind === UiNameKind::Button ? $this->ports->references->buttonGlyph($name) : null;
                if ($glyph !== null) {
                    $node->data->set(UiNameRenderer::GLYPH, $glyph);
                }
                continue;
            }
            if (self::insideHeadingOrLink($node)) {
                continue;
            }

            if ($node instanceof AppName && !isset($shown[$node->id])) {
                [$kind, $key] = explode(':', $node->id, 2);
                $glyph = $this->ports->references->icon($kind, $key);
                if ($glyph !== null) {
                    $node->data->set(AppName::GLYPH, $glyph);
                    $shown[$node->id] = true;
                }
            }
        }
    }

    /** Whether a node sits in a heading or a link. */
    private static function insideHeadingOrLink(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof Heading || $parent instanceof Link) {
                return true;
            }
        }

        return false;
    }

    /** Whether a node sits in a heading. */
    private static function insideHeading(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof Heading) {
                return true;
            }
        }

        return false;
    }

    /** Whether a node sits inside a link, where a second link cannot nest. */
    private static function insideLink(Node $node): bool
    {
        for ($parent = $node->parent(); $parent !== null; $parent = $parent->parent()) {
            if ($parent instanceof Link) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks that each `*UI Name*` names something the app shows, and holds no lone reference.
     */
    private function uiNames(Document $document): void
    {
        foreach ($this->nodes($document, Emphasis::class) as $emphasis) {
            if ($emphasis->getOpeningDelimiter() !== '*') {
                continue;
            }

            $references = [];
            $other      = false;
            foreach ($emphasis->children() as $child) {
                if ($child instanceof AppName) {
                    $references[] = '{' . $child->id . '}';
                } elseif (!$child instanceof Text || trim($child->getLiteral()) !== '') {
                    $other = true;
                }
            }
            if ($references !== [] && !$other) {
                $this->problems[] = 'wraps ' . implode(' ', $references) . ' in *, and a reference reads as a UI name already';
                continue;
            }

            $name = UiNames::normalize(StringContainerHelper::getChildText($emphasis));
            if ($this->uiNames !== null && !$this->uiNames->has($name)) {
                $this->problems[] = 'names *' . $name . '*, which no label, title or option in Tabularr reads';
            }
        }
    }

    private function headings(Document $document): void
    {
        $ids = new HeadingIds();
        foreach ($this->nodes($document, Heading::class) as $heading) {
            $text = trim(StringContainerHelper::getChildText($heading));
            if ($heading->getLevel() === 1) {
                $this->problems[] = 'uses a level 1 heading, "' . $text . '", and the page title is the only one';
            }

            $id = $ids->next($text);
            $heading->data->set('attributes/id', $id);
            $this->ids[] = $id;
            if ($heading->getLevel() === 2 || $heading->getLevel() === 3) {
                $this->toc[] = ['level' => $heading->getLevel(), 'id' => $id, 'text' => $text];
            }
        }
        foreach ($this->nodes($document, HtmlBlock::class) as $html) {
            $this->earlierName($html, $ids);
        }
    }

    /**
     * Puts the name of an `<!-- earlier name: TEXT -->` into the heading above it, once every heading
     * of the page has its id. A comment above it is another earlier name of the same heading.
     */
    private function earlierName(HtmlBlock $html, HeadingIds $ids): void
    {
        $comment = trim($html->getLiteral());
        if (preg_match('~^<!--\s*earlier\b~', $comment) !== 1) {
            return;
        }
        $heading = $html->previous();
        if (preg_match(HeadingIds::EARLIER_NAME, $comment, $m) !== 1 || !$heading instanceof Heading) {
            $this->problems[] = 'has ' . $comment . ', and an earlier name reads <!-- earlier name: TEXT --> on a line of its own right under its heading';

            return;
        }
        $id = $ids->earlier($m[1]);
        if ($id === null) {
            $this->problems[] = 'gives a heading the earlier name "' . $m[1] . '", which another heading of the page has or had';

            return;
        }
        $heading->prependChild(new EarlierName($id));
        $html->detach();
    }

    /**
     * Turns a quote whose first line is `[!NOTE]` or `[!CAUTION]` into a callout.
     */
    private function callout(BlockQuote $quote): void
    {
        $paragraph = $quote->firstChild();
        if (!$paragraph instanceof Paragraph) {
            return;
        }

        $marker = [];
        $text   = '';
        foreach ($paragraph->children() as $inline) {
            if ($inline instanceof Newline) {
                $marker[] = $inline;
                break;
            }
            if (!$inline instanceof Text) {
                return;
            }
            $marker[] = $inline;
            $text    .= $inline->getLiteral();
        }

        if (preg_match('/^\[!([A-Z]+)\]\s*$/', $text, $m) !== 1) {
            return;
        }
        if (!in_array($m[1], Callout::KINDS, true)) {
            $this->problems[] = 'uses the alert [!' . $m[1] . '], and the site has NOTE and CAUTION';

            return;
        }

        foreach ($marker as $inline) {
            $inline->detach();
        }
        if (!$paragraph->hasChildren()) {
            $paragraph->detach();
        }

        $callout = new Callout($m[1]);
        foreach ($quote->children() as $child) {
            $callout->appendChild($child);
        }
        $quote->replaceWith($callout);
    }

    /**
     * Turns a paragraph holding one `shot:` image into a figure. Any other image is refused.
     */
    private function image(Image $image): void
    {
        $alt       = trim(StringContainerHelper::getChildText($image));
        $url       = $image->getUrl();
        $paragraph = $image->parent();
        $name      = str_starts_with($url, 'shot:') ? substr($url, 5) : null;

        if ($name === null) {
            $this->problems[] = 'shows the image ' . $url . ', and a page shows screenshots only, as shot:name';
            $image->replaceWith(new Text($alt));

            return;
        }

        $narrow = false;
        $others = [];
        if ($paragraph instanceof Paragraph) {
            foreach ($paragraph->children() as $inline) {
                if ($inline === $image) {
                    continue;
                }
                $literal = $inline instanceof Text ? trim($inline->getLiteral()) : null;
                if ($literal === '{.narrow}' && $inline->previous() === $image) {
                    $narrow = true;
                } elseif ($literal !== '') {
                    $others[] = $inline;
                }
            }
        }

        if (!$paragraph instanceof Paragraph || $others !== [] || preg_match(self::SHOT_NAME, $name) !== 1) {
            $this->problems[] = 'has the shot "' . $url . '" inside other text or with a bad name';
            $image->replaceWith(new Text($alt));

            return;
        }

        $paragraph->replaceWith(new Shot($name, $alt, trim((string) $image->getTitle()), $narrow));
    }

    /**
     * Places the list of the pages under this one where the page's comment stands.
     */
    private function pageList(HtmlBlock $html): void
    {
        if (trim($html->getLiteral()) !== PageList::MARKER) {
            return;
        }
        if ($this->children === [] || $this->facts === null) {
            $this->problems[] = 'places the list of the pages under it, and it has none';
            $html->detach();

            return;
        }

        $html->replaceWith($this->facts->pageList($this->children, $this->ports->links, $this->ports->references));
    }

    /**
     * Gathers the blocks between `<!-- fold Label -->` and `<!-- /fold -->` into a fold. It runs
     * before the tabs, so a fold can stand in a tab.
     */
    private function folds(Document $document): void
    {
        $fold = null;
        $node = $document->firstChild();
        while ($node !== null) {
            $next   = $node->next();
            $marker = $node instanceof HtmlBlock ? self::foldMarker($node) : null;
            if ($marker === null) {
                $fold?->appendChild($node);
            } elseif ($marker === self::FOLD_CLOSE) {
                if ($fold === null) {
                    $this->problems[] = 'closes a fold it did not open';
                } else {
                    $this->checkFold($fold);
                }
                $fold = null;
                $node->detach();
            } else {
                if ($fold !== null) {
                    $this->problems[] = 'opens a fold inside a fold, and the page format has one level';
                }
                $fold = $this->newFold($marker);
                $node->replaceWith($fold);
            }
            $node = $next;
        }

        if ($fold !== null) {
            $this->problems[] = 'opens the fold "' . $fold->label . '" and does not close it';
        }
        foreach ($this->nodes($document, HtmlBlock::class) as $html) {
            if (self::foldMarker($html) !== null) {
                $this->problems[] = 'places a fold comment inside another block, and a fold stands at the page\'s top level or in a tab';
            }
        }
    }

    /**
     * A fold with an anchor no heading or other fold on the page holds. The anchor stays out of
     * `$ids`, so no page can link to text a reader may have left closed.
     */
    private function newFold(string $label): Fold
    {
        $plain = str_replace('`', '', $label);
        if (!str_ends_with($plain, '?')) {
            $this->problems[] = 'labels a fold "' . $label . '", and a label is a question ending in a question mark';
        }
        if (substr_count($label, '`') % 2 === 1) {
            $this->problems[] = 'labels a fold "' . $label . '" with a backtick it does not close';
        }
        if (in_array($plain, $this->folds, true)) {
            $this->problems[] = 'has two folds labeled "' . $plain . '"';
        }
        $this->folds[] = $plain;

        $base = (string) preg_replace('/-{2,}/', '-', (new SlugNormalizer())->normalize($plain));
        $base = $base === '' ? 'fold' : $base;
        $id   = $base;
        for ($n = 1; in_array($id, $this->ids, true) || in_array($id, $this->foldIds, true); $n++) {
            $id = $base . '-' . $n;
        }
        $this->foldIds[] = $id;

        return new Fold($id, $label);
    }

    /**
     * Refuses what a reader who skips every fold could not do without.
     */
    private function checkFold(Fold $fold): void
    {
        if ($fold->firstChild() === null) {
            $this->problems[] = 'leaves the fold "' . $fold->label . '" empty';
        }

        $walker = $fold->walker();
        while (($event = $walker->next()) !== null) {
            $node = $event->getNode();
            if (!$event->isEntering()) {
                continue;
            }
            if ($node instanceof Heading) {
                $this->problems[] = 'writes a heading in the fold "' . $fold->label . '", and the contents column would link to closed text';
            } elseif ($node instanceof Callout && $node->kind === 'CAUTION') {
                $this->problems[] = 'writes a caution in the fold "' . $fold->label . '", and a reader who skips it still needs the warning';
            } elseif ($node instanceof FencedCode && str_contains((string) $node->getInfo(), 'title="')) {
                $this->problems[] = 'writes a titled code block in the fold "' . $fold->label . '", and a command to copy is a step, which stays outside a fold';
            }
        }
    }

    /**
     * What a comment means to a fold: `FOLD_CLOSE`, or the label it opens with, which is empty
     * when it has none. Null for any other comment.
     */
    private static function foldMarker(HtmlBlock $html): ?string
    {
        if (preg_match(self::FOLD_MARKER, trim($html->getLiteral()), $m) !== 1) {
            return null;
        }

        return $m[1] === '/fold' ? self::FOLD_CLOSE : trim(substr($m[1], strlen('fold')));
    }

    /**
     * Gathers the blocks between `<!-- tabs -->` and `<!-- /tabs -->` into tabs, each tab holding
     * the blocks after its own `<!-- tab Label -->`.
     */
    private function tabs(Document $document): void
    {
        $tabs   = null;
        $panel  = null;
        $number = 0;
        $node   = $document->firstChild();
        while ($node !== null) {
            $next   = $node->next();
            $marker = $node instanceof HtmlBlock ? self::tabMarker($node) : null;
            if ($marker === null) {
                if ($tabs !== null) {
                    $this->addToTab($panel, $node);
                }
            } elseif ($marker === 'open') {
                if ($tabs !== null) {
                    $this->problems[] = 'opens tabs inside tabs, and the page format has one level';
                }
                $tabs  = new Tabs(++$number);
                $panel = null;
                $node->replaceWith($tabs);
            } elseif ($marker === 'close') {
                if ($tabs === null) {
                    $this->problems[] = 'closes tabs it did not open';
                } else {
                    $this->checkTabs($tabs);
                }
                $tabs  = null;
                $panel = null;
                $node->detach();
            } elseif ($tabs === null) {
                $this->problems[] = 'names the tab ' . $marker . ' outside tabs';
                $node->detach();
            } else {
                $panel = new TabPanel($marker, (new SlugNormalizer())->normalize($marker));
                $tabs->appendChild($panel);
                $node->detach();
            }
            $node = $next;
        }

        if ($tabs !== null) {
            $this->problems[] = 'opens tabs it does not close';
        }
        foreach ($this->nodes($document, HtmlBlock::class) as $html) {
            if (self::tabMarker($html) !== null) {
                $this->problems[] = 'places a tab comment inside another block, and tabs stand at the page\'s top level';
            }
        }
    }

    private function addToTab(?TabPanel $panel, Node $node): void
    {
        if ($panel === null) {
            $this->problems[] = 'writes text in tabs before the first tab';
        } elseif ($node instanceof Heading) {
            $this->problems[] = 'writes a heading in a tab, and a hidden tab would hide what the contents column links to';
        }
        $panel?->appendChild($node);
    }

    private function checkTabs(Tabs $tabs): void
    {
        $slugs = [];
        foreach ($tabs->children() as $panel) {
            if ($panel instanceof TabPanel) {
                $slugs[] = $panel->slug;
                if ($panel->firstChild() === null) {
                    $this->problems[] = 'leaves the tab ' . $panel->label . ' empty';
                }
            }
        }
        if (count($slugs) < 2) {
            $this->problems[] = 'has tabs with fewer than two tabs';
        }
        if (count($slugs) !== count(array_unique($slugs))) {
            $this->problems[] = 'has two tabs with one label in the same tabs';
        }
    }

    /**
     * What a comment means to tabs: `open`, `close` or a tab's label, or null for any other.
     */
    private static function tabMarker(HtmlBlock $html): ?string
    {
        if (preg_match(self::TAB_MARKER, trim($html->getLiteral()), $m) !== 1) {
            return null;
        }

        return match (true) {
            $m[1] !== ''         => 'open',
            ($m[2] ?? '') !== '' => 'close',
            default              => $m[3] ?? '',
        };
    }

    /**
     * Turns a comment `<!-- api:NAME -->` into the list it names. Any other HTML stays escaped.
     */
    private function specBlock(HtmlBlock $html): void
    {
        if (preg_match('/^<!--\s*api:([a-z-]+)\s*-->$/', trim($html->getLiteral()), $m) !== 1) {
            return;
        }
        if (!isset(SpecBlock::NAMES[$m[1]])) {
            $this->problems[] = 'places the list api:' . $m[1] . ', and the site has ' . implode(', ', array_keys(SpecBlock::NAMES));

            return;
        }

        $html->replaceWith(new SpecBlock($m[1]));
    }

    /**
     * Rewrites a link to another page's `.md` file or to a site path into its address.
     */
    private function link(Link $link): void
    {
        $url = $link->getUrl();
        if (str_starts_with($url, '#')) {
            $this->anchors[] = ['file' => $this->file, 'anchor' => substr($url, 1)];

            return;
        }

        if (preg_match(self::PAGE_LINK, $url, $m) !== 1) {
            if (preg_match('~^/(?!/)~', $url) === 1) {
                $this->setAddress($link, $this->ports->links->path($url));
            } elseif (preg_match('~^(?:https?:|mailto:)~', $url) !== 1) {
                $this->problems[] = 'links to ' . $url . ', which is neither a page nor an address';
            }

            return;
        }

        $target = $this->resolve(dirname($this->file) . '/' . rawurldecode($m[1]));
        $page   = $target === null ? null : $this->menu->findFile($target);
        if ($page === null || $target === null) {
            $this->problems[] = 'links to ' . $url . ', which is not a page';

            return;
        }

        $anchor = $m[2] ?? '';
        if ($anchor !== '') {
            $this->anchors[] = ['file' => $target, 'anchor' => $anchor];
        }
        $this->setAddress($link, $this->ports->links->page($page, $anchor));
    }

    /**
     * Points the link at its address, or leaves its text in its place when it has none.
     */
    private function setAddress(Link $link, ?string $address): void
    {
        if ($address !== null) {
            $link->setUrl($address);

            return;
        }

        foreach ($link->children() as $child) {
            $link->insertBefore($child);
        }
        $link->detach();
    }

    /**
     * Folds `.` and `..` out of a path under the content folder, or null if it leaves it.
     */
    private function resolve(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * Groups the page into sections: the text before the first `##` heading, then each heading
     * with what follows it. On a `steps: true` page each section before the first thematic break
     * is a numbered step instead, and the break itself is dropped.
     */
    private function groupSections(Document $document): void
    {
        $stepping = $this->steps;
        $list     = null;
        $number   = 0;
        $current  = null;
        $node     = $document->firstChild();
        while ($node !== null) {
            $next = $node->next();
            if ($stepping && $node instanceof ThematicBreak) {
                $node->detach();
                $stepping = false;
                $current  = null;
                $node     = $next;
                continue;
            }

            if ($node instanceof Heading && $node->getLevel() === 2) {
                if ($stepping) {
                    if ($list === null) {
                        $list = new StepList();
                        $node->insertBefore($list);
                    }
                    $current = new Step(++$number);
                    $list->appendChild($current);
                } else {
                    $current = new Section();
                    $node->insertBefore($current);
                }
            } elseif ($current === null) {
                $current = new Section();
                $node->insertBefore($current);
            }

            $current->appendChild($node);
            $node = $next;
        }

        if ($this->steps && $list === null) {
            $this->problems[] = 'sets steps: true and has no ## heading to number';
        }
    }
}
