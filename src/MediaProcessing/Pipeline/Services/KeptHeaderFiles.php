<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\AppDataRoot;
use App\Core\Files\FolderListing;
use App\Core\Utils\PathNormalizer;

/**
 * The folder under the data root with one {@see KeptHeaderFile} for each MKV that is edited where it stands
 * now, or whose edit was stopped and has not been settled yet. A file is named after the path of its video,
 * so two edits of one video never have two.
 */
class KeptHeaderFiles
{
    private const string ENDING = '.header';

    /** @param string|null $directory Stands in for the folder under the data root in a test. */
    public function __construct(private readonly ?string $directory = null) {}

    /** The file of the video at `$path`, locked, which is made when there is none. Null when the disk refuses it. */
    public function of(string $path): ?KeptHeaderFile
    {
        $directory = $this->directory();
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return null;
        }

        return KeptHeaderFile::open($directory . '/' . self::nameFor($path), true);
    }

    /** Whether the file at `$file`, one of {@see all()}, is the one of the video at `$path`. */
    public function isOf(string $file, string $path): bool
    {
        return basename($file) === self::nameFor($path);
    }

    private static function nameFor(string $path): string
    {
        return sha1(PathNormalizer::onDiskKey($path)) . self::ENDING;
    }

    /** @return list<string> The path of every file, those of edits that run now among them. */
    public function all(): array
    {
        $directory = $this->directory();
        $names = is_dir($directory) ? @FolderListing::scan($directory) ?: [] : [];

        return array_values(array_map(
            static fn(string $name): string => $directory . '/' . $name,
            array_filter($names, static fn(string $name): bool => str_ends_with($name, self::ENDING)),
        ));
    }

    private function directory(): string
    {
        return $this->directory ?? AppDataRoot::runtimeDir() . '/' . AppDataRoot::MKV_EDITS_FOLDER;
    }
}
