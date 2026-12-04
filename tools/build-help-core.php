<?php

declare(strict_types=1);

/**
 * The help build: the app's answers to the page format's ports, and the build that writes `help/`.
 *
 * `tools/build-help.php` runs `HelpBuild::build()`, and `HelpBuildTest` builds every page with it.
 * The app reads the folder through `App\Web\Help\HelpPages` and renders no Markdown itself.
 * docs/HELP_PAGES.md describes the folder.
 */

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpPages;
use App\Web\Help\HelpTopic;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\HelpPageMarkup;
use Site\Content\AppNames;
use Site\Content\ContentScanner;
use Site\Content\TaskCatalog;
use Site\Content\UiNameKind;
use Site\Markdown\MarkdownRenderer;
use Site\Markdown\Ports\AppReferences;
use Site\Markdown\Ports\BlockMarkup;
use Site\Markdown\Ports\MarkdownPorts;
use Site\Markdown\Ports\PageLinks;
use Site\Markdown\Ports\SectionHeading;
use Site\Markdown\Ports\ShotFrames;
use Site\Menu\Menu;
use Site\Menu\MenuPage;
use Site\View\Shots;
use Site\View\SiteBlocks;
use Site\View\SiteIcons;

/**
 * Links a shipped page to its `/help/` address, and any other page to the website.
 *
 * A page the app does not ship renders as its text alone while `HelpPages::WEBSITE` is empty.
 */
final readonly class HelpLinks implements PageLinks
{
    public function page(MenuPage $page, string $anchor): ?string
    {
        $url = in_array($page->section, HelpPages::SECTIONS, true)
            ? HelpPages::PREFIX . $page->url()
            : self::website($page->url());

        return $url === null || $anchor === '' ? $url : $url . '#' . $anchor;
    }

    public function path(string $path): ?string
    {
        foreach (HelpPages::SECTIONS as $section) {
            if (str_starts_with($path, '/' . $section . '/')) {
                return HelpPages::PREFIX . $path;
            }
        }

        return self::website($path);
    }

    private static function website(string $path): ?string
    {
        return HelpPages::WEBSITE === '' ? null : rtrim(HelpPages::WEBSITE, '/') . $path;
    }
}

/**
 * Names a reference as `site/data/app-names.json` does, and links a page or a setting into the app.
 *
 * A task links to its manual page through `HelpLinks`, which the page renderer asks, so this
 * answers no address for one.
 */
final readonly class HelpReferences implements AppReferences
{
    public function __construct(
        private AppNames $names,
    ) {}

    public function label(string $kind, string $key): ?string
    {
        return $this->names->label($kind, $key);
    }

    public function href(string $kind, string $key): ?string
    {
        if ($this->label($kind, $key) === null) {
            return null;
        }

        return match ($kind) {
            'page'    => self::pageUrl($key),
            'setting' => self::settingUrl($key, $this->names->toArray()['settings'][$key]['page'] ?? ''),
            default   => null,
        };
    }

    public function icon(string $kind, string $key): ?string
    {
        return $this->names->icon($kind, $key);
    }

    public function uiNameKind(string $name, bool $calledAButton = false): UiNameKind
    {
        return $this->names->uiNameKind($name, $calledAButton);
    }

    public function buttonGlyph(string $name): ?string
    {
        return $this->names->buttonGlyph($name);
    }

    /**
     * The address of a page id: `Settings`, `Settings.<Case>`, an `AppDestination` case or the Media Table.
     */
    public static function pageUrl(string $id): ?string
    {
        if ($id === HelpTopic::MEDIA_TABLE) {
            return '/';
        }
        $destination = self::destination($id);

        return $destination === null ? null : AppLink::url($destination);
    }

    private static function settingUrl(string $key, string $pageId): ?string
    {
        $destination = self::destination($pageId);

        return $destination === null ? null : AppLink::url($destination, setting: $key);
    }

    private static function destination(string $id): AppDestination|SettingsDestination|null
    {
        foreach ([...AppDestination::cases(), ...SettingsDestination::cases()] as $case) {
            if (HelpTopic::pageId($case) === $id) {
                return $case;
            }
        }

        return null;
    }
}

/**
 * Renders a shot through `HelpPageMarkup`, and records each shot with a file that a page shows.
 */
final class HelpShots implements ShotFrames
{
    /** @var array<string, true> */
    public array $used = [];

    /**
     * @param string $shotDir The folder holding `dark/` and `light/` screenshots.
     */
    public function __construct(
        private readonly string $shotDir,
    ) {}

    public function html(string $name, string $alt, string $caption, bool $narrow): string
    {
        $exists = is_file($this->shotDir . '/dark/' . $name . '.jpg');
        if ($exists) {
            $this->used[$name] = true;
        }

        return HelpPageMarkup::shot(
            $name,
            $alt,
            $caption,
            $narrow,
            $exists,
            $this->hasLight($name),
            Shots::sizeAttributes($this->shotDir . '/dark/' . $name . '.jpg'),
            Shots::sizeAttributes($this->shotDir . '/light/' . $name . '.jpg'),
        );
    }

    public function hasLight(string $name): bool
    {
        return is_file($this->shotDir . '/light/' . $name . '.jpg');
    }
}

/**
 * Renders the page format's elements with the app's own markup, which `HelpPageMarkup` holds.
 */
final readonly class HelpBlocks implements BlockMarkup
{
    public function callout(string $kind, string $bodyHtml): string
    {
        return HelpPageMarkup::callout($kind, $bodyHtml);
    }

    public function code(string $language, string $title, string $codeHtml): string
    {
        $case = SiteIcons::codeIcon($language, $title);

        return HelpPageMarkup::code($language, $title, $codeHtml, $case === null ? null : Icon::from($case));
    }

    public function caveat(): string
    {
        return HelpPageMarkup::caveat();
    }

    public function pageList(string $summary, array $groups, int $level): string
    {
        return HelpPageMarkup::pageList($summary, $groups, $level);
    }

    public function tabs(int $number, array $tabs): string
    {
        return HelpPageMarkup::tabs($number, $tabs);
    }

    /** Only the website's search links to a fold, so the app's copy draws no anchor. */
    public function fold(string $id, string $labelHtml, string $bodyHtml): string
    {
        return HelpPageMarkup::fold($labelHtml, $bodyHtml);
    }

    public function inlineCode(string $codeHtml): string
    {
        return HelpPageMarkup::inlineCode($codeHtml);
    }

    public function inlineCodeKept(string $codeHtml): string
    {
        return HelpPageMarkup::inlineCodeKept($codeHtml);
    }

    public function table(string $sectionsHtml): string
    {
        return HelpPageMarkup::table(SiteIcons::markHeaders(
            $sectionsHtml,
            static fn(string $case): string => HelpPageMarkup::headerIcon(Icon::from($case), in_array($case, SiteIcons::GOLD, true)),
        ), SiteBlocks::keepsFirstColumn($sectionsHtml));
    }

    public function section(?SectionHeading $heading, string $bodyHtml): string
    {
        return HelpPageMarkup::section($heading?->id, $heading?->titleHtml ?? '', $bodyHtml);
    }

    public function steps(string $itemsHtml): string
    {
        return HelpPageMarkup::steps($itemsHtml);
    }

    public function step(int $number, SectionHeading $heading, string $bodyHtml): string
    {
        return HelpPageMarkup::step($number, $heading->id, $heading->titleHtml, $bodyHtml);
    }

    public function uiName(string $html, UiNameKind $kind, ?string $glyph = null): string
    {
        return match ($kind) {
            UiNameKind::Button   => HelpPageMarkup::buttonName($html, $glyph),
            UiNameKind::MenuItem => HelpPageMarkup::menuItemName($html),
            UiNameKind::Plain    => HelpPageMarkup::uiName($html),
        };
    }

    public function reference(string $name, ?string $href, ?string $glyph): string
    {
        return HelpPageMarkup::reference($name, $href, $glyph);
    }
}

/**
 * Writes every guide and manual page into a folder the app reads as its help.
 *
 * The folder holds `index.json`, one HTML fragment per page under `pages/`, and the shots the
 * pages show under `shots/dark/` and `shots/light/`.
 */
final class HelpBuild
{
    /**
     * Builds the folder, and returns every problem a page has. A build with a problem writes nothing.
     *
     * @param string $siteRoot The folder holding `content/`, `data/app-names.json` and `public/shots/`.
     * @return array{pages: int, shots: int, problems: list<string>}
     */
    public static function build(string $siteRoot, string $out): array
    {
        $scanner = new ContentScanner($siteRoot . '/content');
        $scan    = $scanner->scan();
        $menu    = Menu::fromArray($scan['menu']);
        $shots   = new HelpShots($siteRoot . '/public/shots');
        $ports   = new MarkdownPorts(new HelpLinks(), new HelpReferences(AppNames::fromFile($siteRoot . '/' . AppNames::FILE)), $shots, new HelpBlocks());
        $render  = new MarkdownRenderer($scanner, $menu, $ports, null, null, TaskCatalog::fromFile($siteRoot . '/' . TaskCatalog::FILE));

        $problems  = $scan['problems'];
        $fragments = [];
        $sections  = [];
        foreach (HelpPages::SECTIONS as $section) {
            $groups = [];
            foreach ($menu->groups($section) as $group) {
                $pages = [];
                foreach ([$group->page(), ...$group->pages] as $page) {
                    $rendered = $render->render($page);
                    foreach ($rendered->problems as $problem) {
                        $problems[] = $page->file . ' ' . $problem;
                    }
                    $path              = ltrim($page->url(), '/');
                    $fragments[$path]  = $rendered->bodyHtml;
                    $pages[]           = [
                        'path'        => $path,
                        'title'       => $page->title,
                        'description' => $page->description,
                        'where'       => $page->where,
                        'minutes'     => $rendered->minutesToRead(),
                        'toc'         => $rendered->toc,
                        'folds'       => $rendered->folds,
                        'help'        => $scan['help'][$page->file] ?? [],
                        'start'       => $scan['start'][$page->file] ?? null,
                        'parent'      => $page->parent,
                    ];
                }
                $overview = array_shift($pages);
                if ($pages !== [] && $overview !== null) {
                    $details  = $scan['groups'][$section . '/' . $group->slug] ?? ['description' => '', 'icon' => ''];
                    $groups[] = [
                        'slug'        => $group->slug,
                        'title'       => $group->title,
                        'description' => $details['description'],
                        'icon'        => $details['icon'],
                        'overview'    => $overview,
                        'pages'       => $pages,
                    ];
                } else {
                    unset($fragments[$section . '/' . $group->slug]);
                }
            }
            $sections[] = ['slug' => $section, 'title' => Menu::SECTIONS[$section], 'groups' => $groups];
        }

        if ($problems !== []) {
            return ['pages' => 0, 'shots' => 0, 'problems' => $problems];
        }

        $problems = self::write($out, $sections, $fragments, $shots, $siteRoot . '/public/shots');

        return ['pages' => count($fragments), 'shots' => count($shots->used), 'problems' => $problems];
    }

    /**
     * Replaces the folder's index, pages and shots, and leaves any other file in it alone.
     *
     * @param list<array<string, mixed>> $sections
     * @param array<string, string> $fragments Each page's body, by its path.
     * @return list<string>
     */
    private static function write(string $out, array $sections, array $fragments, HelpShots $shots, string $shotDir): array
    {
        foreach ([$out . '/pages', $out . '/shots'] as $dir) {
            self::remove($dir);
        }

        $problems = [];
        foreach ($fragments as $path => $html) {
            $file = $out . '/pages/' . $path . '.html';
            if (!self::put($file, $html . "\n")) {
                $problems[] = 'could not write ' . $file;
            }
        }
        foreach (array_keys($shots->used) as $name) {
            $themes = ['dark' => 'dark', 'light' => $shots->hasLight($name) ? 'light' : null];
            foreach (array_filter($themes) as $theme) {
                $target = $out . '/shots/' . $theme . '/' . $name . '.jpg';
                if (!self::makeDir(dirname($target)) || !copy($shotDir . '/' . $theme . '/' . $name . '.jpg', $target)) {
                    $problems[] = 'could not copy the shot ' . $theme . '/' . $name;
                }
            }
        }

        $texts = array_map(self::text(...), $fragments);
        if (!self::put($out . '/' . HelpPages::SEARCH_FILE, json_encode($texts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n")) {
            $problems[] = 'could not write ' . $out . '/' . HelpPages::SEARCH_FILE;
        }

        $index = json_encode(
            ['format' => HelpPages::FORMAT, 'sections' => $sections],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        if (!self::put($out . '/' . HelpPages::INDEX_FILE, $index . "\n")) {
            $problems[] = 'could not write ' . $out . '/' . HelpPages::INDEX_FILE;
        }

        return $problems;
    }

    /** A page's words on one line, without its buttons, as the search reads and shows them. */
    private static function text(string $html): string
    {
        $words = preg_replace(['~<button\b.*?</button>~s', '~<(?:p|li|h[1-6]|td|th|pre|div|summary|figcaption|br)\b[^>]*>~'], ' ', $html);
        $plain = html_entity_decode(strip_tags((string) $words), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $plain));
    }

    private static function put(string $file, string $contents): bool
    {
        return self::makeDir(dirname($file)) && file_put_contents($file, $contents) !== false;
    }

    private static function makeDir(string $dir): bool
    {
        return is_dir($dir) || mkdir($dir, 0o755, true) || is_dir($dir);
    }

    private static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
