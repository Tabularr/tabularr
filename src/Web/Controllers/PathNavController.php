<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathGuard;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleTags\Models\TitleTagUsage;
use App\Library\TitleTags\TitleTagRepository;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\JumpLinks;
use App\Web\Repositories\PathNavRepository;
use App\Web\Templating\ViewRenderer;

/** Serves the toolbar's tags, pin actions and library subfolder lists. */
class PathNavController
{
    /**
     * How many entries the first batch of the check for a first subfolder asks about. The check
     * stops at the first batch that holds a folder, so a library folder of thousands of title
     * folders answers after its first few entries.
     */
    public const int FIRST_BATCH = 16;

    /**
     * How much larger each later batch is than the one before, so a folder that holds no
     * subfolder among thousands of files is still answered in a few asks of its share.
     */
    private const int BATCH_GROWTH = 4;

    public function __construct(
        private readonly PathNavRepository $pathNavRepository,
        private readonly ViewRenderer      $viewRenderer,
        private readonly LibraryRepository $libraryRepository,
        private readonly TitleTagRepository $titleTagRepository,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface    $logger,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    // Tags jump list

    /**
     * GET /partials/path-nav/tags?path=&library_ids=&filter_preset_id=
     *
     * The three scope parameters travel into each row's href, so a new tab lands
     * where a left click would have. The preset travels either way, and the folder
     * and the library only while `ui.tags_all_libraries` is off.
     */
    public function tagsPartial(Request $request): Response
    {
        $catalog = $this->loadTagCatalog();
        if ($catalog === null) {
            return Response::html(self::tagsPanelError('Failed to load tags.'));
        }

        return Response::html($this->renderTagsPanel($request, $catalog, ''));
    }

    /**
     * POST /partials/path-nav/tags/pin toggles one pin and re-renders the panel.
     *
     * The response is the rendered list, not a status the client would re-sort.
     * A pin decides the row order, so the server is the only thing that knows it.
     */
    public function toggleTagPin(Request $request): Response
    {
        $tagKey = trim($request->getStringInput('tag_key'));
        if ($tagKey === '') {
            return Response::html(self::tagsPanelError('Tag key is required.'), 400);
        }

        // The catalog decides the key before the write, not after it. renderTagsPanel()
        // drops a pin no live tag answers, so an unknown or archived key would be
        // written and then written away again: two writes for one click, and one round
        // trip with a key in `app_settings` that names no tag. A button left over from a
        // panel opened before a merge is enough to send one.
        $catalog = $this->loadTagCatalog();
        if ($catalog === null) {
            return Response::html(self::tagsPanelError('Failed to load tags.'), 500);
        }
        if (!in_array($tagKey, self::catalogKeys($catalog), true)) {
            return Response::html(self::tagsPanelError('That tag is no longer available.'), 400);
        }

        $pins = $this->pathNavRepository->loadTagPins();
        $notice = '';
        $index = array_search($tagKey, $pins, true);
        if ($index !== false) {
            unset($pins[$index]);
            $pins = array_values($pins);
        } elseif (count($pins) >= SettingsRegistry::PATH_NAV_TAG_PINS_MAX) {
            // The pin is refused rather than absorbed. Dropping the oldest pin to
            // make room would unpin a tag the user never touched.
            $notice = 'Pin limit reached (' . SettingsRegistry::PATH_NAV_TAG_PINS_MAX . '). Unpin one first.';
        } else {
            $pins[] = $tagKey;
        }

        if ($notice === '') {
            $persistResult = $this->pathNavRepository->persistTagPins($pins)->log($this->resultHandler, __METHOD__);
            if ($persistResult->isFailure()) {
                return Response::html(self::tagsPanelError('Failed to save the pin.'), 500);
            }
        }

        return Response::html($this->renderTagsPanel($request, $catalog, $notice));
    }

    /**
     * The unarchived catalog, or null when it could not be read.
     *
     * One read per request. Both tags endpoints render the panel, and the pin toggle
     * has to judge its key against the same list the render will.
     *
     * @return list<TitleTagUsage>|null
     */
    private function loadTagCatalog(): ?array
    {
        $result = $this->titleTagRepository->listCatalog(false)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }

        /** @var list<TitleTagUsage> $catalog */
        $catalog = $result->getValue();

        return $catalog;
    }

    /**
     * @param list<TitleTagUsage> $catalog
     * @return list<string>
     */
    private static function catalogKeys(array $catalog): array
    {
        return array_map(static fn(TitleTagUsage $usage): string => $usage->tag->tagKey, $catalog);
    }

    /** The one-line failure the tags panel swaps in, in place of a list. */
    private static function tagsPanelError(string $message): string
    {
        return EmptyState::line($message, error: true);
    }

    /**
     * Build the tags panel from the live catalog.
     *
     * Archived tags are omitted. A pin naming an archived tag, or one since deleted,
     * is dropped here and written back, so a stale key cannot outlive the tag it
     * named. A merge rewrites the pin instead, in the merge transaction.
     *
     * The three scope values are read as input rather than query, because the pin
     * toggle is a POST carrying them in its body. Read from the query alone, a pin
     * would hand every row back an href with no path, library or preset in it.
     *
     * @param list<TitleTagUsage> $catalog
     */
    private function renderTagsPanel(Request $request, array $catalog, string $notice): string
    {
        $storedPins = $this->pathNavRepository->loadTagPins();
        $liveKeys = self::catalogKeys($catalog);
        $pins = array_values(array_filter(
            $storedPins,
            static fn(string $key): bool => in_array($key, $liveKeys, true),
        ));
        if ($pins !== $storedPins) {
            $this->pathNavRepository->persistTagPins($pins)->log($this->resultHandler, __METHOD__);
        }

        // Each row's href names what its left click keeps from the tab: a tag in every library
        // is a jump, and a tag inside the current places is a lens alone that keeps them all.
        $jumpLinks = new JumpLinks(
            JumpLinks::tabFromRequest($request),
            $this->pathNavRepository->jumpKeepsFilterPreset(),
            $this->pathNavRepository->jumpKeepsSearch(),
            $this->pathNavRepository->jumpKeepsTempFilter(),
        );

        return $this->viewRenderer->render('partials/path-nav-tags.php', [
            'tags'              => self::orderTagsForPanel($catalog, $pins),
            'pinnedKeys'        => $pins,
            'tagsAllLibraries'  => $this->pathNavRepository->tagsAllLibraries(),
            'jumpLinks'         => $jumpLinks,
            'notice'            => $notice,
        ]);
    }

    /**
     * Pinned tags in pin order, then everything else by label.
     *
     * The catalog arrives ordered by `sort_order, label_normalized`; the
     * remainder keeps that order, which is the label order the panel promises.
     *
     * @param list<TitleTagUsage> $catalog
     * @param list<string> $pins
     * @return list<TitleTagUsage>
     */
    private static function orderTagsForPanel(array $catalog, array $pins): array
    {
        $byKey = [];
        foreach ($catalog as $usage) {
            $byKey[$usage->tag->tagKey] = $usage;
        }

        $ordered = [];
        foreach ($pins as $key) {
            if (isset($byKey[$key])) {
                $ordered[] = $byKey[$key];
            }
        }
        foreach ($catalog as $usage) {
            if (!in_array($usage->tag->tagKey, $pins, true)) {
                $ordered[] = $usage;
            }
        }

        return $ordered;
    }

    /** GET /partials/path-nav/subfolders?path=<path> returns the folder list HTML for the breadcrumb chevron. */
    public function subfoldersPartial(Request $request): Response
    {
        $path = trim($request->getStringInput('path'));
        // Only a folder inside a library is asked about, so a request never makes the server
        // reach a path, or a share on another computer, that it names.
        if ($path !== '' && !PathGuard::isAllowed($path, $this->libraryPaths())) {
            return Response::html('', 403);
        }
        // A share is asked from a child, so a silent one answers at once.
        $isFolder = $path === '' ? false : $this->rootGuard->directoryExists($path);
        if ($isFolder === null) {
            return Response::html(EmptyState::line('The drive that holds this folder is not answering.'));
        }
        if (!$isFolder) {
            return Response::html(EmptyState::line('No subfolders found.'));
        }

        $subfolders = $this->subfolders($path, false) ?? [];
        sort($subfolders);

        $html = $this->viewRenderer->render('partials/path-nav-subfolders.php', [
            'path'       => $path,
            'subfolders' => $subfolders,
        ]);
        return Response::html($html);
    }

    /** GET /ui/path-nav/check-subfolders?paths[]=<path1>&paths[]=<path2> is the lightweight batch check. */
    public function checkSubfolders(Request $request): Response
    {
        /** @var string[] $rawPaths */
        $rawPaths = $request->getQueryParam('paths', []);
        if (!is_array($rawPaths)) {
            $this->logger->notice('checkSubfolders paths must be an array', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'paths must be an array'], 400);
        }

        /** @var array<string, bool> $results */
        $results = [];
        $libraryPaths = $this->libraryPaths();

        foreach ($rawPaths as $path) {
            if (!is_string($path)) {
                continue;
            }
            $path = trim($path);
            // A folder outside every library, or whose drive is not answering, offers no
            // chevron, as one with none does. The first is never asked about.
            $results[$path] = $path !== ''
                && PathGuard::isAllowed($path, $libraryPaths)
                && ($this->subfolders($path, true) ?? []) !== [];
        }

        return Response::json(['ok' => true, 'data' => $results]);
    }

    /**
     * The configured library paths, which bound every folder this controller asks about.
     *
     * @return list<string>
     */
    private function libraryPaths(): array
    {
        $result = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? array_values(array_map(strval(...), $result->getValue())) : [];
    }

    /**
     * The names of the folders directly inside `$path`, the first one alone when `$firstOnly`,
     * [] when there are none or it is not a folder, or null when its drive gave no answer. A
     * share is asked from a child, so a silent one answers at once.
     *
     * The first one alone is asked for in batches, in the order the folder lists its entries,
     * from {@see self::FIRST_BATCH} entries upward, and the asking stops at the first batch that
     * holds a folder.
     *
     * @return list<string>|null
     */
    private function subfolders(string $path, bool $firstOnly): ?array
    {
        $entries = $this->rootGuard->listFolder($path);
        if ($entries === null) {
            return null;
        }
        $names = $entries === false ? [] : array_values(array_filter($entries, static fn(string $entry): bool => $entry !== '.' && $entry !== '..'));
        $subfolders = [];
        $size = $firstOnly ? self::FIRST_BATCH : max(1, count($names));
        for ($start = 0; $start < count($names); $start += $size, $size *= self::BATCH_GROWTH) {
            $batch = array_slice($names, $start, $size);
            $answers = $this->rootGuard->ask(array_map(static fn(string $name): array => [DiskOps::IS_DIR, $path . '/' . $name], $batch));
            foreach ($batch as $index => $name) {
                if (($answers[$index] ?? false) === true) {
                    $subfolders[] = $name;
                    if ($firstOnly) {
                        return $subfolders;
                    }
                }
            }
        }

        return $subfolders;
    }

}
