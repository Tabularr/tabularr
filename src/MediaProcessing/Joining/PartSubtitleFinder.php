<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;

/** Groups the subtitle files beside the parts, and says when the files beside them cannot all be joined. */
final readonly class PartSubtitleFinder
{
    private const array IMAGE_EXTENSIONS = ['sub', 'idx', 'sup', 'pgs'];

    /**
     * @param non-empty-list<string> $partPaths In part order.
     * @param list<string> $folderNames
     */
    public static function find(array $partPaths, array $folderNames): PartSubtitleSet
    {
        $byPart = [];
        $names = [];
        $ignoreCase = SidecarFiles::ignoresCase(dirname($partPaths[0]), $folderNames);
        foreach ($partPaths as $index => $path) {
            $video = basename($path);
            $byPart[$index] = [];
            foreach (SidecarFiles::sidecarNames($video, $folderNames, $ignoreCase) as $name) {
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $category = FileTypeService::getCategory($extension);
                if ($category === FileTypeService::CATEGORY_AUDIO) {
                    return PartSubtitleSet::problem(PartSubtitleProblem::ExternalAudio, $name);
                }
                if ($category !== FileTypeService::CATEGORY_SUBTITLE) {
                    continue;
                }
                if (in_array($extension, self::IMAGE_EXTENSIONS, true)) {
                    return PartSubtitleSet::problem(PartSubtitleProblem::Images, $name);
                }
                if (!SubtitleRetimer::canRetime($extension)) {
                    return PartSubtitleSet::problem(PartSubtitleProblem::UnknownFormat, $name);
                }
                $suffix = substr($name, strlen(SidecarFiles::stem($video)));
                $byPart[$index][strtolower($suffix)] = PathNormalizer::join(dirname($path), $name);
                $names[strtolower($suffix)] ??= [$suffix, $name];
            }
        }

        $grouped = [];
        foreach ($names as $key => [$suffix, $name]) {
            foreach ($byPart as $index => $held) {
                if (!isset($held[$key])) {
                    return PartSubtitleSet::problem(PartSubtitleProblem::MissingFromPart, $name, $index + 1);
                }
                $grouped[$suffix][] = $held[$key];
            }
        }

        return PartSubtitleSet::of($grouped);
    }
}
