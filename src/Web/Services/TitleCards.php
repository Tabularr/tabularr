<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Libraries\LibraryRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\TitleCard;
use App\Web\Models\TitleCardPage;
use App\Web\Query\TitleSortValues;
use App\Web\Repositories\TitleCardRepository;

/**
 * The Posters view's page: its cards, where each one's poster comes from, and whether the table
 * stands inside a title, which shows as Folder view.
 */
class TitleCards
{
    /** The most files one request asks the titles of, which app/title-lanes keeps to. */
    public const int TITLE_FILES_MAX = 500;

    public function __construct(
        private readonly TitleCardRepository $cards,
        private readonly LibraryRepository $libraries,
        private readonly ConnectionRegistry $connections,
        private readonly ArtworkProxyUrlBuilder $urls,
        private readonly CachedTitleArtwork $artwork,
        private readonly TitleSortValues $sortValues,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether the request shows titles rather than files. Inside a title it shows the title's
     * files as Folder view does, and the chosen view stays Posters. A library's own folder is never
     * inside a title, because a title kept loose in it has that folder as its own. A request for
     * named files, as a copy of rows makes, reads those files.
     */
    public function showsTitles(MediaQueryState $state): bool
    {
        if (!$state->postersView || $state->onlyFileIds !== null) {
            return false;
        }
        $path = rtrim($state->path, '/');
        if ($path === '') {
            return true;
        }
        $roots = $this->libraries->listPathStrings(null, true)->log($this->resultHandler, __METHOD__);
        foreach ($roots->isSuccess() ? $roots->getValue() : [] as $root) {
            if (PathNormalizer::normalize($root) === PathNormalizer::normalize($path)) {
                return true;
            }
        }
        $inside = $this->cards->isInsideTitle($path)->log($this->resultHandler, __METHOD__);

        return $inside->isSuccess() && !$inside->getValue();
    }

    /**
     * Whether the view's sort waits for its values. A request of the page's own reads them, see
     * {@see TitleSortValues}, and the table is asked for again.
     */
    public function sortIsPending(MediaQueryState $state): bool
    {
        return $state->showsTitles && $this->sortValues->hasToBePrepared($state->postersSort, $state->postersSortHeld || $state->knownTotalRows !== null);
    }

    /**
     * Reads the values of a slow sort, see {@see TitleSortValues::prepare()}.
     *
     * @return Result<string>
     */
    public function prepareSort(string $columnKey, string $ticket): Result
    {
        return $this->sortValues->prepare($columnKey, $ticket);
    }

    /**
     * One block of the view as the rows {@see \App\Web\Presenters\MediaGridRows} builds from.
     *
     * @return Result<array{page: TitleCardPage, rows: list<array{card: TitleCard, poster: string, poster_held: bool}>}>
     */
    public function page(MediaQueryState $state): Result
    {
        $read = $this->cards->fetchPage($state)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $page = $read->getValue();
        $provided = $this->titlesWithAProviderPoster($page->cards);
        $rows = [];
        foreach ($page->cards as $card) {
            $fromProvider = !$card->sourceMayHoldPoster && isset($provided[$card->id]);
            $poster = match (true) {
                $card->sourceMayHoldPoster => $this->urls->build($card->id, 'poster'),
                $fromProvider => $this->urls->buildProvider($card->id, 'poster'),
                default => '',
            };
            $version = $poster === '' ? null : $this->artwork->posterVersion($card->id, $fromProvider);
            // The address changes with the picture, so a browser keeps a copy until then. One whose
            // source is to be asked has none, and reaches the app.
            $rows[] = ['card' => $card, 'poster' => $version === null || $version === '' ? $poster : $poster . '&v=' . $version, 'poster_held' => $version !== null];
        }

        return Result::successWithArray(['page' => $page, 'rows' => $rows], 'Titles block prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folder of the title each file belongs to, and no entry for a file of none.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, string>>
     */
    public function foldersOfFiles(array $fileIds): Result
    {
        $folders = $this->cards->titleFoldersOfFiles(array_slice($fileIds, 0, self::TITLE_FILES_MAX));
        if ($folders->isFailure()) {
            return $folders;
        }

        return Result::successWithArray(array_filter($folders->getValue(), static fn(string $path): bool => mb_check_encoding($path, 'UTF-8')), '', LogLevel::Debug);
    }

    /**
     * The titles no other source has a poster for and a usable provider does.
     *
     * @param list<TitleCard> $cards
     * @return array<int, true>
     */
    private function titlesWithAProviderPoster(array $cards): array
    {
        $ids = array_map(
            static fn(TitleCard $card): int => $card->id,
            array_filter($cards, static fn(TitleCard $card): bool => !$card->sourceMayHoldPoster),
        );
        $keys = $this->cards->providerPosterConnections(array_values($ids))->log($this->resultHandler, __METHOD__);
        $held = [];
        foreach ($keys->isSuccess() ? $keys->getValue() : [] as $titleId => $connectionKeys) {
            foreach ($connectionKeys as $key) {
                if ($this->connections->getConnection($key)?->isUsable() === true) {
                    $held[$titleId] = true;
                }
            }
        }

        return $held;
    }

    /** The card size the view draws at, one of the setting's values. */
    public static function cardSize(string $value): string
    {
        return in_array($value, SettingsRegistry::POSTERS_CARD_SIZES, true) ? $value : SettingsRegistry::defaultFor('ui.posters_card_size');
    }
}
