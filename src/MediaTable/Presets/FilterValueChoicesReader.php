<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Libraries\LibraryRepository;

/**
 * Reads the extension groups and the libraries a saved rule's values can name.
 */
final readonly class FilterValueChoicesReader
{
    public function __construct(
        private ExtensionGroups $extensionGroups,
        private LibraryRepository $libraryRepository,
        private ResultHandler $resultHandler,
    ) {}

    /** What is here now. Libraries that could not be read are not known, so a save takes every name. */
    public function read(): FilterValueChoices
    {
        $listed = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $listed->isSuccess() ? $listed->getValue() : [];

        return FilterValueChoices::ofGroups($this->extensionGroups, $listed->isSuccess() ? FilterValueChoices::libraryIds($libraries) : null);
    }
}
