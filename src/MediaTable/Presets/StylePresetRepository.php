<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Thin caching wrapper around {@see UiPresetRepository} for style presets.
 *
 * Every style-preset read goes through {@see VersionedCache}; every write
 * bumps the {@see CacheNamespace::STYLE_PRESETS} version so cross-worker
 * caches invalidate.
 */
final class StylePresetRepository
{
    public function __construct(
        private readonly UiPresetRepository $uiPresetRepository,
        private readonly VersionedCache     $cache,
        private readonly ResultHandler      $resultHandler,
    ) {}

    /**
     * Returns the canonical style-preset state array, cached across workers.
     *
     * @return Result<array<mixed>>
     */
    public function getStylePresets(): Result
    {
        /** @var Result<array<mixed>> */
        return $this->cache->get(
            CacheNamespace::STYLE_PRESETS,
            'state',
            fn(): Result => $this->uiPresetRepository->getStylePresets(),
        );
    }

    /**
     * @param array<string, mixed> $configData
     * @return Result<array<mixed>>
     */
    public function saveStylePreset(string $name, array $configData, ?string $presetId = null, ?FilterValueChoices $choices = null, ?PresetSourceNote $source = null, ?string $description = null): Result
    {
        $result = $this->uiPresetRepository->saveStylePreset($name, $configData, $presetId, $choices, $source, $description);
        $this->bumpCache();

        return $result;
    }

    /** @return Result<array<mixed>> */
    public function duplicateStylePreset(string $presetId): Result
    {
        $result = $this->uiPresetRepository->duplicateStylePreset($presetId);
        $this->bumpCache();

        return $result;
    }

    /** @return Result<array<mixed>> */
    public function deleteStylePreset(string $presetId): Result
    {
        $result = $this->uiPresetRepository->deleteStylePreset($presetId);
        $this->bumpCache();

        return $result;
    }

    /** @return Result<array<mixed>> */
    public function setStylePresetHidden(string $presetId, bool $hidden): Result
    {
        $result = $this->uiPresetRepository->setStylePresetHidden($presetId, $hidden);
        $this->bumpCache();

        return $result;
    }

    /**
     * Bump the STYLE_PRESETS cache version so all workers see the latest data.
     *
     * It is best-effort and never fails the main write. Save, duplicate, delete, and hide call
     * it, and an external caller such as the import calls it directly.
     */
    public function bumpCache(): void
    {
        $bumpResult = $this->cache->bump(CacheNamespace::STYLE_PRESETS);
        $this->resultHandler->log($bumpResult, __METHOD__);
    }
}
