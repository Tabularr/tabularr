<?php

declare(strict_types=1);

namespace App\Library\Extensions;

use App\Config\AppSettingsRepository;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Manages the configurable file extension groups.
 *
 * A group is stored as a JSON object in app_settings under the key `extensions.groups`, and
 * only the user's overrides are persisted, because `ExtensionGroupDefaults::BUILT_IN_GROUPS`
 * supplies the base. A read merges the two and the user's override wins.
 *
 * A group value is a list of lowercase extension strings with no dots.
 */
class ExtensionGroupService implements ExtensionGroups
{
    private const string SETTINGS_KEY = 'extensions.groups';


    public function __construct(
        private readonly AppSettingsRepository   $appSettingsRepository,
        private readonly VersionedCache $cache,
        private readonly ResultHandler  $resultHandler,
    ) {}

    // -------------------------------------------------------------------------
    // Read
    // -------------------------------------------------------------------------

    /**
     * Returns the merged groups (built-in defaults + DB overrides).
     *
     * @return array<string, list<string>>
     */
    public function getMergedGroups(): array
    {
        return ExtensionGroupDefaults::merge($this->getOverrides());
    }

    /**
     * The merged groups as {@see updateGroup()} would leave them. A name or a list it refuses
     * leaves them as they are.
     *
     * @return array<string, list<string>>
     */
    public function mergedGroupsWith(string $name, string $extensions): array
    {
        $merged = $this->getMergedGroups();
        $name = $this->normalizeName($name);
        $exts = $this->parseExtensions($extensions);
        if (array_key_exists($name, $merged) && $exts !== []) {
            $merged[$name] = $exts;
        }

        return $merged;
    }

    /**
     * The merged groups as {@see deleteGroup()} would leave them. A name it refuses leaves them
     * as they are.
     *
     * @return array<string, list<string>>
     */
    public function mergedGroupsWithout(string $name): array
    {
        return ExtensionGroupDefaults::merge(array_diff_key($this->getOverrides(), [$this->normalizeName($name) => true]));
    }

    /**
     * Panel-chip membership for one extension, video, audio, image or subtitle from the
     * merged groups, or null when the extension is in none of the four.
     *
     * Identity does not read it, because {@see FileTypeService::isPrimaryMediaExtension} stays
     * on the code map. A user removing `mkv` from `video` changes the chips and `@video`
     * rather than which files earn a title.
     */
    public function panelCategoryOf(string $extension): ?string
    {
        $ext = strtolower(ltrim(trim($extension), '.'));
        if ($ext === '') {
            return null;
        }

        $merged = $this->getMergedGroups();
        foreach (FileTypeService::PANEL_CATEGORIES as $category) {
            if (in_array($ext, $merged[$category] ?? [], true)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Returns the user overrides stored in the database, which may be empty.
     *
     * @return array<string, list<string>>
     */
    public function getOverrides(): array
    {
        return $this->cache->get(CacheNamespace::EXTENSION_GROUPS, 'overrides', $this->loadOverridesFromDb(...));
    }

    /**
     * @return array<string, list<string>>
     */
    private function loadOverridesFromDb(): array
    {
        $result = $this->appSettingsRepository->getByKey(self::SETTINGS_KEY);
        if ($result->isFailure()) {
            return [];
        }

        $data = $result->getValue();
        $value = $data['value'] ?? null;

        /** @var array<string, list<string>> $overrides */
        $overrides = is_array($value) ? $value : [];
        return $overrides;
    }

    // -------------------------------------------------------------------------
    // Write
    // -------------------------------------------------------------------------

    /**
     * Creates a user-defined group. It fails when the name is already used by a built-in or
     * user-defined group.
     *
     * @return Result<null>
     */
    public function createGroup(string $name, string $extensions): Result
    {
        $name = $this->normalizeName($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Group name is required.');
        }

        $exts = $this->parseExtensions($extensions);
        if ($exts === []) {
            return Result::invalidArgumentFailure('At least one extension is required.');
        }

        $overrides = $this->getOverrides();
        $merged = ExtensionGroupDefaults::merge($overrides);

        if (array_key_exists($name, $merged)) {
            return Result::invalidArgumentFailure('Group "' . LogText::name($name) . '" already exists.');
        }

        $overrides[$name] = $exts;
        return $this->saveOverrides($overrides);
    }

    /**
     * Updates the extension list of a group, whether a built-in override or a user-defined
     * one.
     *
     * @return Result<null>
     */
    public function updateGroup(string $name, string $extensions): Result
    {
        $name = $this->normalizeName($name);
        if ($name === '') {
            return Result::invalidArgumentFailure('Group name is required.');
        }

        $exts = $this->parseExtensions($extensions);
        if ($exts === []) {
            return Result::invalidArgumentFailure('At least one extension is required.');
        }

        $merged = ExtensionGroupDefaults::merge($this->getOverrides());
        if (!array_key_exists($name, $merged)) {
            return Result::invalidArgumentFailure('Group "' . LogText::name($name) . '" not found.');
        }

        $overrides = $this->getOverrides();
        $overrides[$name] = $exts;
        return $this->saveOverrides($overrides);
    }

    /**
     * Deletes or resets a group. A user-defined group is removed, and a built-in group loses
     * its override and returns to the built-in list.
     *
     * @return Result<null>
     */
    public function deleteGroup(string $name): Result
    {
        $name = $this->normalizeName($name);
        $overrides = $this->getOverrides();
        $merged = ExtensionGroupDefaults::merge($overrides);

        if (!array_key_exists($name, $merged)) {
            return Result::invalidArgumentFailure('Group "' . LogText::name($name) . '" not found.');
        }

        unset($overrides[$name]);
        return $this->saveOverrides($overrides);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function normalizeName(string $name): string
    {
        // Lowercase, allowing letters, digits and hyphens.
        return strtolower(trim(preg_replace('/[^a-z0-9-]/', '-', strtolower(trim($name))) ?? $name));
    }

    /**
     * The extensions of a comma list, lowercase and without a leading dot, as a group stores
     * them, so `.ASS` is stored as `ass`.
     *
     * @return list<string>
     */
    public function parseExtensions(string $raw): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn(string $e): string => ltrim(strtolower(trim($e)), '.'), explode(',', $raw)),
            static fn(string $extension): bool => $extension !== '',
        )));
    }

    /** @param array<string, list<string>> $overrides
     * @return Result<null>
     */
    private function saveOverrides(array $overrides): Result
    {
        /** @var array<string, list<string>> $overrides */
        /** @var Result<null> $saveResult */
        $saveResult = $this->appSettingsRepository->upsertJson(
            self::SETTINGS_KEY,
            $overrides,
        );

        if ($saveResult->isSuccess()) {
            $bumpResult = $this->cache->bump(CacheNamespace::EXTENSION_GROUPS);
            $this->resultHandler->log($bumpResult, __METHOD__);
        }

        return $saveResult;
    }
}
