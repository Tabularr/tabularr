<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\UiPreset;

/** Builds a request-scoped style evaluator from the active presets. */
final class StyleEvaluatorFactory
{
    public function __construct(
        private readonly MediaServerGroupVisibility $mediaServerGroupVisibility,
        private readonly ExtensionGroupService $extensionGroupService,
        private readonly LibraryRepository $libraryRepository,
    ) {}

    /**
     * @param list<UiPreset> $activePresets
     */
    public function create(array $activePresets): StyleEvaluator
    {
        return new StyleEvaluator(
            $activePresets,
            $this->mediaServerGroupVisibility,
            extensionGroups: $this->extensionGroupService->getMergedGroups(),
            libraryNames: $this->libraryRepository->loadNameMap(...),
            libraryFolderPaths: $this->libraryRepository->loadFolderPathMap(...),
        );
    }
}
