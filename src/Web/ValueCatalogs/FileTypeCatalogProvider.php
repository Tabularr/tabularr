<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\Library\Extensions\FileTypeName;
use App\Web\Repositories\FileExtensionCountRepository;

/**
 * The file types the File Type field can show, such as "MKV Video", named by
 * {@see FileTypeName}: the type of every extension Tabularr knows, the type of every other
 * extension the library holds, and "File" for a file without an extension. Each type carries
 * its extensions as aliases, so typing `mkv` finds "MKV Video".
 *
 * The library's extensions come from {@see FileExtensionCountRepository}, which reads an index
 * and is cached. Asking the library for the distinct types instead works the type out for every
 * file, which took about two seconds on a library of 138,000 files.
 */
final class FileTypeCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly FileExtensionCountRepository $fileExtensions,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::FileType;
    }

    #[\Override]
    public function supplied(): array
    {
        // A failed read leaves the known types, and library() reports the failure.
        $entries = [];
        foreach (FileTypeName::names($this->libraryExtensions() ?? []) as $name => $extensions) {
            $entries[] = new CatalogEntry((string) $name, (string) $name, $extensions);
        }

        return $entries;
    }

    #[\Override]
    public function library(): Result
    {
        $read = $this->fileExtensions->extensions();
        if ($read->isFailure()) {
            return $read;
        }
        $names = [];
        foreach (array_column($read->getValue(), 'extension') as $extension) {
            $name = FileTypeName::of((string) $extension);
            $names[$name] = $name;
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray(array_values($names));
        return $result;
    }

    /** @return list<string>|null the extensions the library holds, or null when the read failed */
    private function libraryExtensions(): ?array
    {
        $read = $this->fileExtensions->extensions();

        return $read->isSuccess() ? array_map('strval', array_column($read->getValue(), 'extension')) : null;
    }
}
