<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\FavoritePathLabel;
use App\Web\Presenters\JumpLinks;
use App\Web\Repositories\PathNavRepository;
use App\Web\Templating\ViewRenderer;

/** Serves the shared Favorites and Recent panels in navigation and destination modes. */
final class PathListController
{
    public function __construct(
        private readonly PathNavRepository $pathNavRepository,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** Renders Favorites with an optional add or edit form. */
    public function favorites(Request $request): Response
    {
        $form = null;
        $notice = '';
        $kind = $request->getStringInput('form');
        if ($kind === 'add') {
            $form = self::formData($request);
            if ($form['label'] === '') {
                $form['label'] = FavoritePathLabel::suggest($form['path']);
            }
        } elseif ($kind === 'edit') {
            $id = $request->getStringInput('id');
            foreach ($this->pathNavRepository->loadFavorites() as $favorite) {
                if ($favorite['id'] === $id) {
                    $form = [...$favorite, 'editId' => $id];
                    break;
                }
            }
            if ($form === null) {
                $notice = 'Favorite not found.';
                $this->logger->notice($notice . ' id=' . $id, LogCategory::forClass(self::class), __METHOD__);
            }
        }
        return $this->renderFavorites($request, $form, $notice);
    }

    /** Saves a favorite and keeps refused values in the open form. */
    public function saveFavorite(Request $request): Response
    {
        $form = self::formData($request);
        $saved = $this->pathNavRepository->saveFavorite(
            $form['editId'],
            $form['path'],
            $form['label'],
            $form['icon'],
            $form['group'],
        )->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $notice = $saved->isInvalidArgumentFailure() ? ReaderMessage::of($saved) : 'Failed to save favorite.';
            return $this->renderFavorites($request, $form, $notice);
        }
        return $this->renderFavorites($request);
    }

    /** Removes a favorite and renders any persistence failure inside the panel. */
    public function deleteFavorite(Request $request): Response
    {
        $id = trim($request->getStringInput('id'));
        if ($id === '') {
            $this->logger->notice('Favorite ID is required.', LogCategory::forClass(self::class), __METHOD__);
            return $this->renderFavorites($request, notice: 'Favorite ID is required.');
        }
        $removed = $this->pathNavRepository->removeFavorite($id)->log($this->resultHandler, __METHOD__);
        return $this->renderFavorites($request, notice: $removed->isFailure() ? 'Failed to delete favorite.' : '');
    }

    /** Renders the searchable Recent panel. */
    public function recent(Request $request): Response
    {
        return $this->renderRecent($request);
    }

    /** Clears Recent and renders any persistence failure inside the panel. */
    public function clearRecent(Request $request): Response
    {
        $cleared = $this->pathNavRepository->clearRecentPaths()->log($this->resultHandler, __METHOD__);
        return $this->renderRecent($request, $cleared->isFailure() ? 'Failed to clear history.' : '');
    }

    /** Records an accepted toolbar navigation. */
    public function addRecentPath(Request $request): Response
    {
        $path = PathNormalizer::normalize(trim($request->getStringInput('path')));
        if ($path === '') {
            $this->logger->notice('Recent path is required.', LogCategory::forClass(self::class), __METHOD__);
            return Response::json(['ok' => false, 'error' => 'Path is required.'], 400);
        }
        $saved = $this->pathNavRepository->addRecentPath($path)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'Failed to save history.'], 500);
        }
        return Response::json(['ok' => true, 'data' => $this->pathNavRepository->loadRecentPaths()]);
    }

    /** @return array{path: string, label: string, group: string, icon: string, editId: string} */
    private static function formData(Request $request): array
    {
        return [
            'path' => $request->getStringInput('path'),
            'label' => $request->getStringInput('label'),
            'group' => $request->getStringInput('group'),
            'icon' => PathNavRepository::normalizeFavoriteIcon($request->getStringInput('icon', 'fa-folder')),
            'editId' => trim($request->getStringInput('id')),
        ];
    }

    /** @param array{path: string, label: string, group: string, icon: string, editId: string}|null $form */
    private function renderFavorites(Request $request, ?array $form = null, string $notice = ''): Response
    {
        return Response::html($this->viewRenderer->render('partials/path-list-favorites.php', [
            'mode' => self::mode($request),
            'favorites' => $this->pathNavRepository->loadFavorites(),
            'form' => $form,
            'notice' => $notice,
            'jumpLinks' => $this->jumpLinks($request),
        ]));
    }

    /** Renders Recent with the same notice contract as Favorites. */
    private function renderRecent(Request $request, string $notice = ''): Response
    {
        return Response::html($this->viewRenderer->render('partials/path-list-recent.php', [
            'mode' => self::mode($request),
            'history' => $this->pathNavRepository->loadRecentPaths(),
            'favoriteIds' => $this->favoriteIdsByPath(),
            'notice' => $notice,
            'jumpLinks' => $this->jumpLinks($request),
        ]));
    }

    /**
     * Builds each row's href from the tab state the request carries, so a new tab from a row
     * keeps what a left click keeps.
     */
    private function jumpLinks(Request $request): JumpLinks
    {
        return new JumpLinks(
            JumpLinks::tabFromRequest($request),
            $this->pathNavRepository->jumpKeepsFilterPreset(),
            $this->pathNavRepository->jumpKeepsSearch(),
            $this->pathNavRepository->jumpKeepsTempFilter(),
        );
    }

    /**
     * The first favorite's id for each normalized path, so a Recent row can mark a saved path.
     * @return array<string, string>
     */
    private function favoriteIdsByPath(): array
    {
        $ids = [];
        foreach ($this->pathNavRepository->loadFavorites() as $favorite) {
            $ids[PathNormalizer::normalize($favorite['path'])] ??= $favorite['id'];
        }
        return $ids;
    }

    /** Missing or unrecognized modes use the toolbar navigation mode. */
    private static function mode(Request $request): PathListMode
    {
        return PathListMode::tryFrom($request->getStringInput('mode')) ?? PathListMode::Navigate;
    }

}
