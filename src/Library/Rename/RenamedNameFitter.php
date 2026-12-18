<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\EpisodeTitles;
use App\Core\Files\LongNameMode;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TitleCutRules;
use App\Core\Files\WholeWordFit;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;

/**
 * Fits the name a rename gives a file through {@see LongNamePolicy}, so a rename task and its
 * preview compute the same name, and shortens a name in place at whole words for Shorten
 * Long Filenames.
 *
 * A video keeps room for the sidecars that follow it and for a standard `.en.forced.srt`. A
 * subtitle is refused rather than cut, because a cut subtitle no longer pairs with its video.
 * A rename that keeps the current name is never fitted or refused, and the folder never changes.
 */
class RenamedNameFitter
{
    public function __construct(
        private readonly LongNamePolicy $longNamePolicy,
        private readonly SidecarFiles   $sidecarFiles,
    ) {}

    /**
     * The path the file at `$currentPath` is written under when a rename asks for `$newPath`.
     *
     * `$withSidecars` says the video's sidecars follow it, so their suffixes are reserved.
     * A `$listing` lists each folder once across a run or a preview. A task whose own option
     * chose the mode passes it as `$override`. A name that carries a conflict counter passes its
     * end from the counter on as `$keptEnd`, such as `2.mkv`, so the title is cut and the counter stays.
     * A rename that wrote the titles of the file's episodes into the name passes them as
     * `$episodeTitles`, so a name whose titles hold their joiner is cut where one title ends, as
     * Sonarr cuts it.
     *
     * @return Result<string>
     */
    public function fit(
        string $currentPath,
        string $newPath,
        bool $withSidecars,
        ?LongNameMode $override = null,
        ?SidecarFolderListing $listing = null,
        ?string $keptEnd = null,
        ?EpisodeTitles $episodeTitles = null,
    ): Result {
        $newName = basename($newPath);
        if ($newName === basename($currentPath)) {
            return Result::successWithString($newPath, 'The name does not change.', LogLevel::Debug);
        }

        $suffixes = null;
        if (SidecarFiles::isVideo(basename($currentPath))) {
            $suffixes = $withSidecars ? $this->sidecarSuffixes($currentPath, $listing) : [];
        }

        return $this->longNamePolicy->fit($newPath, $suffixes, self::isSubtitle($newName), $override, $keptEnd, $episodeTitles);
    }

    /**
     * What the name of the file at `$path` becomes when its titles are cut at whole words,
     * under `$rules`, until its client path fits `$pathLimit` units, for Shorten Long
     * Filenames. The video's sidecars follow it, so their suffixes are reserved, and a
     * subtitle is never cut.
     */
    public function shorten(string $path, int $pathLimit, TitleCutRules $rules, ?SidecarFolderListing $listing = null): WholeWordFit
    {
        $name = basename($path);
        $suffixes = SidecarFiles::isVideo($name) ? $this->sidecarSuffixes($path, $listing) : null;

        return $this->longNamePolicy->shortenAtWholeWords($path, $suffixes, self::isSubtitle($name), $pathLimit, $rules);
    }

    /** Whether the name's extension is a subtitle extension in {@see FileTypeService}. */
    private static function isSubtitle(string $name): bool
    {
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0
            && FileTypeService::getCategory(substr($name, $dot + 1)) === FileTypeService::CATEGORY_SUBTITLE;
    }

    /**
     * The suffixes beyond the video's stem of its sidecars in the folder now. A folder that
     * cannot be listed has none.
     *
     * @return list<string>
     */
    private function sidecarSuffixes(string $videoPath, ?SidecarFolderListing $listing): array
    {
        $videoPath = PathNormalizer::normalize($videoPath);
        $directory = dirname($videoPath);
        $names = $listing?->names($directory);
        if ($names === null) {
            $listed = $this->sidecarFiles->folderNames($directory);
            $names = $listed->isSuccess() ? $listed->getValue() : [];
            $listing?->remember($directory, $names);
        }
        $videoName = basename($videoPath);
        $stemLength = strlen(SidecarFiles::stem($videoName));

        return array_map(static fn(string $name): string => substr($name, $stemLength), SidecarFiles::sidecarNames($videoName, $names, SidecarFiles::ignoresCase($directory, $names)));
    }
}
