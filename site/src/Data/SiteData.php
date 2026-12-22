<?php

declare(strict_types=1);

namespace Site\Data;

use Site\Api\ApiBuilder;
use Site\Api\ApiReference;
use Site\Api\ConditionKeys;
use Site\Changelog\Changelog;
use Site\Changelog\ChangelogReader;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Content\TaskCatalog;
use Site\Http\StaticFiles;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuPage;
use Site\Releases\DownloadNames;
use Site\Releases\Releases;
use Site\Search\SearchIndex;
use Site\Search\SearchIndexBuilder;

/**
 * The site's prepared data, built from the sources by one builder.
 *
 * A release tree carries the result as `data/site-data.php`, a PHP array that OPcache keeps in
 * memory. Without that file, as on the development server, each part is built from the
 * sources on the request that needs it.
 *
 * @phpstan-import-type MenuArray from Menu
 * @phpstan-import-type ReferenceArray from ApiReference
 * @phpstan-import-type ChangelogArray from Changelog
 * @phpstan-import-type RecordArray from SearchIndex
 * @phpstan-import-type NamesArray from AppNames
 * @phpstan-import-type CatalogArray from TaskCatalog
 * @phpstan-import-type ConditionKeyArray from ConditionKeys
 * @phpstan-type SiteDataArray array{menu: MenuArray, api: ReferenceArray, changelog: ChangelogArray, search: list<RecordArray>, names: NamesArray, tasks: CatalogArray, conditions: list<ConditionKeyArray>, presets: bool, feedback: bool}
 */
final class SiteData
{
    public const string DATA_FILE = 'data/site-data.php';

    /** The API description a release tree serves at `/openapi.json`. */
    public const string SPEC_FILE = 'public/openapi.json';

    private ?Menu $menu = null;

    private ?ApiReference $api = null;

    private ?Changelog $changelog = null;

    private ?SearchIndex $search = null;

    private ?AppNames $names = null;

    private ?TaskCatalog $tasks = null;

    private ?ConditionKeys $conditions = null;

    private ?bool $presets = null;

    private ?bool $feedback = null;

    /**
     * @param SiteDataArray|null $prepared The contents of `DATA_FILE`, when the tree has one.
     */
    private function __construct(
        private readonly string $siteRoot,
        private readonly ?array $prepared,
    ) {}

    /**
     * Reads the prepared data of a release tree, or builds from the sources when it has none.
     */
    public static function load(string $siteRoot): self
    {
        $file = $siteRoot . '/' . self::DATA_FILE;
        if (!is_file($file)) {
            return new self($siteRoot, null);
        }

        /** @var SiteDataArray $prepared */
        $prepared = require $file;

        return new self($siteRoot, $prepared);
    }

    /**
     * Builds every part from the sources, as `build-release.php` writes it.
     *
     * @return SiteDataArray
     */
    public static function build(string $siteRoot): array
    {
        $api       = self::buildApi($siteRoot);
        $menu      = self::buildMenu($siteRoot, new ApiReference($api));
        $changelog = self::changelogReader($siteRoot)->read()['versions'];
        $names     = self::namesFile($siteRoot);
        $tasks     = self::tasksFile($siteRoot);
        $keys      = self::conditionsFile($siteRoot);

        return [
            'menu'       => $menu,
            'api'        => $api,
            'changelog'  => $changelog,
            'search'     => self::buildSearch($siteRoot, Menu::fromArray($menu), new ApiReference($api), Changelog::fromArray($changelog), $names, $tasks, $keys),
            'names'      => $names->toArray(),
            'tasks'      => $tasks->toArray(),
            'conditions' => $keys->keys,
            'presets'    => Releases::presetsAreLive($siteRoot . '/content'),
            'feedback'   => Releases::feedbackIsLive($siteRoot . '/content'),
        ];
    }

    /** Whether the preset website is up, which is when both menus and the search link to it. */
    public function presetsAreLive(): bool
    {
        return $this->presets ??= $this->prepared['presets'] ?? Releases::presetsAreLive($this->contentDir());
    }

    /** Whether the feedback form is up, which is when `/feedback` leads to it. */
    public function feedbackIsLive(): bool
    {
        return $this->feedback ??= $this->prepared['feedback'] ?? Releases::feedbackIsLive($this->contentDir());
    }

    public function menu(): Menu
    {
        return $this->menu ??= Menu::fromArray(
            $this->prepared['menu'] ?? self::buildMenu($this->siteRoot, $this->api()),
        );
    }

    public function api(): ApiReference
    {
        return $this->api ??= new ApiReference($this->prepared['api'] ?? self::buildApi($this->siteRoot));
    }

    public function changelog(): Changelog
    {
        return $this->changelog ??= Changelog::fromArray(
            $this->prepared['changelog'] ?? self::changelogReader($this->siteRoot)->read()['versions'],
        );
    }

    public function search(): SearchIndex
    {
        return $this->search ??= new SearchIndex(
            $this->prepared['search'] ?? self::buildSearch($this->siteRoot, $this->menu(), $this->api(), $this->changelog(), $this->names(), $this->tasks(), $this->conditions()),
        );
    }

    /**
     * The app's names a page references, from the prepared data or `site/data/app-names.json`.
     */
    public function names(): AppNames
    {
        return $this->names ??= isset($this->prepared['names'])
            ? new AppNames($this->prepared['names'])
            : self::namesFile($this->siteRoot);
    }

    public static function namesFile(string $siteRoot): AppNames
    {
        return AppNames::fromFile($siteRoot . '/' . AppNames::FILE);
    }

    /**
     * The facts the task pages' blocks render, from the prepared data or `site/data/tasks.json`.
     */
    public function tasks(): TaskCatalog
    {
        return $this->tasks ??= isset($this->prepared['tasks'])
            ? new TaskCatalog($this->prepared['tasks'])
            : self::tasksFile($this->siteRoot);
    }

    public static function tasksFile(string $siteRoot): TaskCatalog
    {
        return TaskCatalog::fromFile($siteRoot . '/' . TaskCatalog::FILE);
    }

    /**
     * The condition keys Filter conditions lists, from the prepared data or the API description.
     */
    public function conditions(): ConditionKeys
    {
        return $this->conditions ??= isset($this->prepared['conditions'])
            ? new ConditionKeys($this->prepared['conditions'])
            : self::conditionsFile($this->siteRoot);
    }

    public static function conditionsFile(string $siteRoot): ConditionKeys
    {
        return ConditionKeys::fromFile(self::specFile($siteRoot));
    }

    /**
     * The reader of the repository's `CHANGELOG.md` and the highlights in `content/changelog/`.
     */
    public static function changelogReader(string $siteRoot): ChangelogReader
    {
        return new ChangelogReader(dirname($siteRoot) . '/CHANGELOG.md', $siteRoot . '/content/changelog');
    }

    public function contentDir(): string
    {
        return $this->siteRoot . '/content';
    }

    /**
     * The API description: the release tree's copy, or the repository's beside the site.
     */
    public static function specFile(string $siteRoot): string
    {
        $copy = $siteRoot . '/' . self::SPEC_FILE;

        return is_file($copy) ? $copy : dirname($siteRoot) . '/' . StaticFiles::SPEC_FILE;
    }

    /**
     * The written groups of each section, and the API's written groups with one group per tag,
     * all by `order`. A written API group with an order past {@see ApiReference::GROUP_ORDER}
     * follows the tags, as Notifications does.
     *
     * @return MenuArray
     */
    private static function buildMenu(string $siteRoot, ApiReference $api): array
    {
        $menu  = self::scanner($siteRoot)->scan()['menu'];
        $names = self::namesFile($siteRoot);
        $menu  = array_map(
            static fn(array $groups): array => array_map(
                static fn(array $group): array => [...$group, 'glyph' => $names->glyph($group['icon'] ?? '') ?? ''],
                $groups,
            ),
            $menu,
        );
        $groups = [...($menu['api'] ?? []), ...$api->menuGroups()];
        usort($groups, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        $menu['api'] = $groups;

        return $menu;
    }

    /**
     * An unreadable description builds a reference with no operation, which `SiteApiTest`
     * refuses.
     *
     * @return ReferenceArray
     */
    private static function buildApi(string $siteRoot): array
    {
        $file = self::specFile($siteRoot);
        $json = is_file($file) ? file_get_contents($file) : false;

        return ApiBuilder::build($json === false ? '{}' : $json);
    }

    /**
     * Renders every written page as the site shows it, so a record's anchor is the page's own.
     *
     * @return list<RecordArray>
     */
    private static function buildSearch(string $siteRoot, Menu $menu, ApiReference $api, Changelog $changelog, AppNames $names, TaskCatalog $tasks, ConditionKeys $conditions): array
    {
        $render = static fn(MenuPage $page): RenderedPage => (new MarkdownRenderer(
            self::scanner($siteRoot),
            $menu,
            MarkdownPorts::site($siteRoot . '/public/shots', $names),
            $page->section === 'api' ? $api : null,
            null,
            $tasks,
            $conditions,
            DownloadNames::load($siteRoot . '/content'),
        ))->render($page);

        return SearchIndexBuilder::build($menu, $api, $changelog, $render, $tasks);
    }

    private static function scanner(string $siteRoot): ContentScanner
    {
        return new ContentScanner($siteRoot . '/content');
    }
}
