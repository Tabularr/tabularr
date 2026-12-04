<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Library\TitleTags\TitleTagPinStore;
use App\Web\Config\WebSettingsReader;

/**
 * Persists shared Favorites and Recent, tag pins and path-navigation preferences in `app_settings`.
 * `saveFavorite()` validates favorites. `removeFavorite()` removes them.
 * `addRecentPath()` normalizes and records paths. `clearRecentPaths()` clears Recent.
 */
final class PathNavRepository implements TitleTagPinStore
{
    public const string FAVORITES_KEY = 'path_nav_favorites';
    public const string RECENT_PATHS_KEY = 'path_nav_recent_paths';
    public const string TAG_PINS_KEY = 'path_nav_tag_pins';

    public function __construct(
        private readonly AppSettingsRepository $settingsRepository,
        private readonly WebSettingsReader $webSettings,
    ) {}

    // Favorites

    /**
     * @return array<int, array{id: string, path: string, label: string, icon: string, group: string}>
     */
    public function loadFavorites(): array
    {
        $value = $this->loadListValue(self::FAVORITES_KEY);

        $favorites = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $favorites[] = [
                'id'    => Cast::toString($item['id'] ?? ''),
                'path'  => Cast::toString($item['path'] ?? ''),
                'label' => Cast::toString($item['label'] ?? ''),
                'icon'  => self::normalizeFavoriteIcon(Cast::toString($item['icon'] ?? '')),
                'group' => Cast::toString($item['group'] ?? ''),
            ];
        }

        return $favorites;
    }

    /**
     * Creates or updates a favorite after checking its path, id and the list limit.
     * @return Result<array<int, array{id: string, path: string, label: string, icon: string, group: string}>>
     */
    public function saveFavorite(string $id, string $path, string $label, string $icon, string $group): Result
    {
        // A favorite is typed into a field, so stray spaces around it are the field's.
        $path = PathNormalizer::normalize(trim($path));
        $id = trim($id);
        if ($path === '') {
            return Result::invalidArgumentFailure('Path is required.', LogLevel::Notice, FavoriteSaveRefusal::EmptyPath);
        }

        $favorites = $this->loadFavorites();
        $index = $id === '' ? false : array_search($id, array_column($favorites, 'id'), true);
        if ($id !== '' && $index === false) {
            return Result::invalidArgumentFailure('Favorite not found.', LogLevel::Notice, FavoriteSaveRefusal::NotFound);
        }

        foreach ($favorites as $key => $favorite) {
            if ($key !== $index && PathNormalizer::normalize($favorite['path']) === $path) {
                return Result::invalidArgumentFailure('That folder is already a favorite.', LogLevel::Notice, FavoriteSaveRefusal::DuplicatePath);
            }
        }

        $maximum = $this->favoritesMax();
        if ($index === false && count($favorites) >= $maximum) {
            return Result::invalidArgumentFailure('Favorites limit reached (' . $maximum . ').', LogLevel::Notice, FavoriteSaveRefusal::LimitReached);
        }

        $favorite = [
            'id'    => $id !== '' ? $id : (string) (int) (microtime(true) * 1000),
            'path'  => $path,
            'label' => trim($label),
            'icon'  => self::normalizeFavoriteIcon($icon),
            'group' => trim($group),
        ];
        if ($index === false) {
            $favorites[] = $favorite;
        } else {
            $favorites[$index] = $favorite;
        }

        $persisted = $this->persistFavorites($favorites);
        if ($persisted->isFailure()) {
            return $persisted;
        }

        return Result::successWithArray($favorites)->withCause($persisted);
    }

    /**
     * Removes a favorite and returns the remaining list.
     * @return Result<array<int, array{id: string, path: string, label: string, icon: string, group: string}>>
     */
    public function removeFavorite(string $id): Result
    {
        $favorites = array_values(array_filter(
            $this->loadFavorites(),
            static fn(array $favorite): bool => $favorite['id'] !== $id,
        ));
        $persisted = $this->persistFavorites($favorites);
        if ($persisted->isFailure()) {
            return $persisted;
        }

        return Result::successWithArray($favorites)->withCause($persisted);
    }

    /** Normalizes a favorite icon to a bare FontAwesome class. */
    public static function normalizeFavoriteIcon(string $icon): string
    {
        $normalized = trim($icon);
        if (mb_strlen($normalized) > 64
            || preg_match('/^fa-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $normalized) !== 1
        ) {
            return 'fa-folder';
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $favorites
     * @return Result<mixed>
     */
    public function persistFavorites(array $favorites): Result
    {
        return $this->settingsRepository->upsertJson(
            self::FAVORITES_KEY,
            array_values($favorites),
        );
    }

    public function favoritesMax(): int
    {
        return $this->webSettings->positiveInt('path_nav.favorites_max');
    }

    // Recent paths

    /**
     * @return array<int, array{path: string, at: int}>
     */
    public function loadRecentPaths(): array
    {
        $value = $this->loadListValue(self::RECENT_PATHS_KEY);

        $history = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $history[] = [
                'path' => Cast::toString($entry['path'] ?? ''),
                'at'   => Cast::toInt($entry['at'] ?? 0),
            ];
        }

        return $history;
    }

    /**
     * @param array<int|string, mixed> $history
     * @return Result<mixed>
     */
    public function persistRecentPaths(array $history): Result
    {
        return $this->settingsRepository->upsertJson(
            self::RECENT_PATHS_KEY,
            array_values($history),
        );
    }

    /**
     * Records a normalized path first, deduplicates it and caps the list.
     * @return Result<mixed>
     */
    public function addRecentPath(string $path): Result
    {
        // A recent path comes from the toolbar's path field, which a person types into.
        $path = PathNormalizer::normalize(trim($path));
        if ($path === '') {
            return Result::success('No path to record.', LogLevel::Debug);
        }

        $history = array_values(array_filter(
            $this->loadRecentPaths(),
            static fn(array $entry): bool => PathNormalizer::normalize($entry['path']) !== $path,
        ));
        array_unshift($history, [
            'path' => $path,
            'at'   => (int) (microtime(true) * 1000),
        ]);
        $history = array_slice($history, 0, $this->recentPathsMax());

        return $this->persistRecentPaths($history);
    }

    /** @return Result<mixed> */
    public function clearRecentPaths(): Result
    {
        return $this->persistRecentPaths([]);
    }

    public function recentPathsMax(): int
    {
        return $this->webSettings->positiveInt('path_nav.recent_paths_max');
    }

    // Tag pins

    /**
     * The tag keys pinned to the top of the path-nav tags list, in pin order.
     *
     * A key names a tag, not a row id, so a rename keeps the pin. The list is
     * stored in pin order and nothing else. Whether a key still resolves to a live,
     * unarchived tag is decided by the caller, against the catalog it is about to
     * render.
     *
     * @return list<string>
     */
    public function loadTagPins(): array
    {
        $pins = [];
        foreach ($this->loadListValue(self::TAG_PINS_KEY) as $entry) {
            $key = trim(Cast::toString($entry));
            if ($key !== '' && !in_array($key, $pins, true)) {
                $pins[] = $key;
            }
        }

        return array_slice($pins, 0, SettingsRegistry::PATH_NAV_TAG_PINS_MAX);
    }

    /**
     * @param list<string> $tagKeys
     * @return Result<mixed>
     */
    public function persistTagPins(array $tagKeys): Result
    {
        return $this->settingsRepository->upsertJson(
            self::TAG_PINS_KEY,
            array_values(array_slice($tagKeys, 0, SettingsRegistry::PATH_NAV_TAG_PINS_MAX)),
        );
    }

    /**
     * Repoint every pin naming the source key at the target key.
     *
     * A merge rewrites the pin rather than dropping it, the same treatment
     * {@see \App\MediaTable\Presets\UiPresetRepository::replaceTitleTagReferences()}
     * gives a saved filter that names the source. Merging "anime" into "animation"
     * otherwise unpins the tag the user cared about. The rewrite keeps the source's
     * position when the target was not pinned, and collapses onto the target's
     * position when it was, so a merge never leaves the same tag pinned twice.
     *
     * @return Result<int>
     */
    public function replacePinnedTitleTag(string $sourceTagKey, string $targetTagKey): Result
    {
        $pins = $this->loadTagPins();
        if ($sourceTagKey === '' || $targetTagKey === '' || !in_array($sourceTagKey, $pins, true)) {
            return Result::successWithInt(0);
        }

        $rewritten = [];
        foreach ($pins as $key) {
            $key = $key === $sourceTagKey ? $targetTagKey : $key;
            if (!in_array($key, $rewritten, true)) {
                $rewritten[] = $key;
            }
        }

        $persisted = $this->persistTagPins($rewritten);
        if ($persisted->isFailure()) {
            return Result::databaseFailure(
                'The pinned title tags could not be rewritten: ' . ReaderMessage::of($persisted),
            )->withFailureReason(MessageAudience::Reader)->withCause($persisted);
        }

        return Result::successWithInt(1, 'Rewrote a pinned title tag.', LogLevel::Debug);
    }

    // Helpers

    /**
     * Load a setting's decoded value as a list, or an empty array when absent
     * or not a JSON array.
     *
     * @return array<int|string, mixed>
     */
    private function loadListValue(string $key): array
    {
        $result = $this->settingsRepository->getByKey($key);
        if ($result->isFailure()) {
            return [];
        }
        $value = $result->getValue()['value'] ?? null;
        return is_array($value) ? $value : [];
    }

    /** A jump to another folder or library keeps the filter preset. */
    public function jumpKeepsFilterPreset(): bool
    {
        return $this->webSettings->bool('ui.jump_keeps_filter_preset');
    }

    /** A jump to another folder or library keeps the search text. */
    public function jumpKeepsSearch(): bool
    {
        return $this->webSettings->bool('ui.jump_keeps_search');
    }

    /** A jump to another folder or library keeps the temporary filter. */
    public function jumpKeepsTempFilter(): bool
    {
        return $this->webSettings->bool('ui.jump_keeps_temp_filter');
    }

    /** Opening a title keeps the filter preset. */
    public function titleKeepsFilterPreset(): bool
    {
        return $this->webSettings->bool('ui.title_keeps_filter_preset');
    }

    /** Opening a title keeps the temporary filter. */
    public function titleKeepsTempFilter(): bool
    {
        return $this->webSettings->bool('ui.title_keeps_temp_filter');
    }

    /** A tag from the path bar's Tags list jumps to every library first. */
    public function tagsAllLibraries(): bool
    {
        return $this->webSettings->bool('ui.tags_all_libraries');
    }

}
