<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use Site\Api\ApiReference;
use Site\Api\ConditionKeys;
use Site\Content\ContentScanner;
use Site\Content\TaskCatalog;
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
use Site\Markdown\Node\Tabs;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\Renderer\AppNameRenderer;
use Site\Markdown\Renderer\CalloutRenderer;
use Site\Markdown\Renderer\CaveatRenderer;
use Site\Markdown\Renderer\CodeBlockRenderer;
use Site\Markdown\Renderer\EarlierNameRenderer;
use Site\Markdown\Renderer\FoldRenderer;
use Site\Markdown\Renderer\InlineCodeRenderer;
use Site\Markdown\Renderer\PageListRenderer;
use Site\Markdown\Renderer\SectionRenderer;
use Site\Markdown\Renderer\ShotRenderer;
use Site\Markdown\Renderer\SpecBlockRenderer;
use Site\Markdown\Renderer\TableRenderer;
use Site\Markdown\Renderer\TabsRenderer;
use Site\Markdown\Renderer\UiNameRenderer;
use Site\Menu\Menu;
use Site\Menu\MenuPage;
use Site\Releases\DownloadNames;

/**
 * Renders a page's Markdown into HTML, as the page format describes it, with the links,
 * names, shots and markup its ports give.
 *
 * Raw HTML is escaped and unsafe links are dropped, so a page can carry no markup of its own.
 */
final readonly class MarkdownRenderer
{
    /**
     * @param ApiReference|null $api The API description's lists a page may place, or null to place nothing.
     * @param UiNames|null $uiNames The names a `*UI Name*` may name, which only the page check passes.
     * @param TaskCatalog|null $tasks The task catalog a task page's blocks render from, or null to place none.
     * @param ConditionKeys|null $conditions The condition keys `<!-- conditions:keys -->` lists, or null to say where they are.
     * @param DownloadNames|null $downloads The names of the published files, or null to name none.
     */
    public function __construct(
        private ContentScanner $content,
        private Menu $menu,
        private MarkdownPorts $ports,
        private ?ApiReference $api = null,
        private ?UiNames $uiNames = null,
        private ?TaskCatalog $tasks = null,
        private ?ConditionKeys $conditions = null,
        private ?DownloadNames $downloads = null,
    ) {}

    public function render(MenuPage $page): RenderedPage
    {
        $files     = ($this->downloads ?? DownloadNames::unpublished())->fill($this->content->body($page->file));
        $blocks    = (new TaskBlocks($this->tasks))->expand($files['text']);
        $keys      = (new ConditionBlocks($this->conditions))->expand($blocks['markdown']);
        $children  = $this->menu->findGroup($page->section, $page->group)?->childrenOf($page) ?? [];
        $markdown  = $keys['markdown'];
        if ($children !== [] && !str_contains($markdown, PageList::MARKER)) {
            $markdown = rtrim($markdown) . "\n\n" . PageList::MARKER . "\n";
        }
        $processor = new PageProcessor($page->file, $page->steps, $this->menu, $this->ports, $this->uiNames, new PageFacts($this->tasks), $children, $page->buttons);

        $environment = new Environment([
            'html_input'         => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 50,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addEventListener(DocumentParsedEvent::class, $processor);
        $environment->addEventListener(DocumentParsedEvent::class, new NavigationPaths(), -10);
        $markup = $this->ports->markup;
        $environment->addRenderer(Emphasis::class, new UiNameRenderer($markup), 10);
        $environment->addRenderer(FencedCode::class, new CodeBlockRenderer($markup), 10);
        $environment->addRenderer(IndentedCode::class, new CodeBlockRenderer($markup), 10);
        $environment->addRenderer(Code::class, new InlineCodeRenderer($markup), 10);
        $environment->addRenderer(Table::class, new TableRenderer($markup), 10);
        $environment->addRenderer(AppName::class, new AppNameRenderer($markup));
        $environment->addRenderer(Caveat::class, new CaveatRenderer($markup));
        $environment->addRenderer(EarlierName::class, new EarlierNameRenderer());
        $environment->addRenderer(Callout::class, new CalloutRenderer($markup));
        $environment->addRenderer(Shot::class, new ShotRenderer($this->ports->shots));
        $environment->addRenderer(Section::class, new SectionRenderer($markup));
        $environment->addRenderer(StepList::class, new SectionRenderer($markup));
        $environment->addRenderer(Step::class, new SectionRenderer($markup));
        $environment->addRenderer(SpecBlock::class, new SpecBlockRenderer($this->api));
        $environment->addRenderer(PageList::class, new PageListRenderer($markup));
        $environment->addRenderer(Tabs::class, new TabsRenderer($markup));
        $environment->addRenderer(Fold::class, new FoldRenderer($markup));

        $html  = (new MarkdownConverter($environment))->convert($markdown)->getContent();
        $words = str_word_count(strip_tags($html));

        return new RenderedPage(
            $html,
            $processor->toc,
            $processor->ids,
            $processor->anchors,
            [...$files['problems'], ...$blocks['problems'], ...$keys['problems'], ...$processor->problems],
            $words,
            $blocks['keys'],
            $processor->folds,
        );
    }
}
