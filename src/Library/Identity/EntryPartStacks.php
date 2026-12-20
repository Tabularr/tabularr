<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\MediaPartParser;

/**
 * Decides the part an episode file is from the other videos of its folder, and renumbers the
 * episode items a stack changes.
 *
 * An episode splits by the rule a film does, which {@see MediaPartParser::stackPart()} reads,
 * so a lone `Willow Corner S01E17 - The Breakup Part 2.mkv` is part 1. A `pt2` scanned alone
 * is part 1, and when its `pt1` arrives the `pt2` item is renumbered to part 2 in place. A song
 * is never a part, because Plex stacks none. See docs/MEDIA_IDENTITY.md "Split files".
 */
class EntryPartStacks
{
    private readonly PartsReadAgain $partsReadAgain;

    public function __construct(
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly MediaPartParser         $mediaPartParser,
        private readonly LoggerInterface         $logger,
    ) {
        $this->partsReadAgain = new PartsReadAgain($mediaIdentityRepository, $mediaPartParser, $logger);
    }

    /**
     * The part a file on an entry item of its title is, after renumbering the items its arrival
     * changes.
     *
     * A video is the part its name stacks to among the folder's other videos on entry items. A
     * companion is the part {@see companionPartFor()} reads. A name with no part index is part 1,
     * and nothing is read.
     */
    public function partFor(int $titleId, MediaKind $kind, string $filePath, string $fileExtension, string $now): int
    {
        if ($fileExtension === '' || !FileTypeService::isPrimaryMediaExtension($fileExtension)) {
            return $this->companionPartFor($titleId, $kind, $filePath);
        }
        $path = PathNormalizer::normalize($filePath);
        $basename = basename($path);
        if (!$this->mediaPartParser->mayStack($basename, $kind)) {
            return 1;
        }
        $rows = $this->folderVideos($titleId, $path);
        $renumbered = $this->renumberFolder($titleId, $kind, $rows, $basename, $now);
        if ($renumbered->isFailure()) {
            $this->logger->warning('Renumbered no part beside ' . LogText::path($path) . ': ' . $renumbered->getMessage(), LogCategory::forClass(self::class));
        }

        return $this->mediaPartParser->stackPart($basename, self::basenames($rows), $kind);
    }

    /**
     * The part of the video whose stem a companion extends at a dot, the longest such stem, so
     * `pt2.en.srt` rides `pt2`. It is part 1 when no video's stem matches, and it writes nothing.
     */
    public function companionPartFor(int $titleId, MediaKind $kind, string $filePath): int
    {
        $path = PathNormalizer::normalize($filePath);
        $basename = basename($path);
        if (!$this->mediaPartParser->mayStack($basename, $kind)) {
            return 1;
        }
        $videos = self::basenames($this->folderVideos($titleId, $path));
        $best = null;
        foreach ($videos as $video) {
            $stem = pathinfo($video, PATHINFO_FILENAME);
            if (str_starts_with($basename, $stem . '.') && ($best === null || strlen($video) > strlen($best))) {
                $best = $video;
            }
        }
        if ($best === null) {
            return 1;
        }
        $others = array_values(array_filter($videos, static fn(string $video): bool => $video !== $best));

        return $this->mediaPartParser->stackPart($best, $others, $kind);
    }

    /**
     * The live videos on the title's entry items in the file's folder, the file itself left out.
     * A failed read logs and gives none, so the file is part 1.
     *
     * @return list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}>
     */
    private function folderVideos(int $titleId, string $path): array
    {
        $files = $this->mediaIdentityRepository->findLiveTitleFiles($titleId);
        if ($files->isFailure()) {
            $this->logger->warning('Read no part stack for ' . LogText::path($path) . ': ' . $files->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        $folder = dirname($path);

        return array_values(array_filter(
            $files->getValue(),
            static fn(array $row): bool => self::isEntryVideo($row)
                && dirname(PathNormalizer::normalize($row['file_path'])) === $folder
                && PathNormalizer::normalize($row['file_path']) !== $path,
        ));
    }

    /**
     * @param list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}> $rows
     * @return list<string>
     */
    private static function basenames(array $rows): array
    {
        return array_map(static fn(array $row): string => basename(PathNormalizer::normalize($row['file_path'])), $rows);
    }

    /**
     * Gives each video of one folder the part its name stacks to, counting the arriving video as a
     * sibling, and returns how many parts changed. See {@see PartsReadAgain}.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}> $folderRows
     * @return Result<int>
     */
    private function renumberFolder(int $titleId, MediaKind $kind, array $folderRows, string $arrivingBasename, string $now): Result
    {
        $names = self::basenames($folderRows);
        $names[] = $arrivingBasename;
        $parts = [];
        foreach ($folderRows as $index => $row) {
            $siblings = $names;
            unset($siblings[$index]);
            $parts[$row['media_item_id']] = [
                'held' => $row['item_part'],
                'read' => $this->mediaPartParser->stackPart($names[$index], array_values($siblings), $kind),
            ];
        }

        return $this->partsReadAgain->renumber($titleId, $parts, $kind, $now);
    }

    /** @param array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int} $row */
    private static function isEntryVideo(array $row): bool
    {
        return $row['item_kind'] === MediaItemKind::MEDIA && $row['item_linked']
            && $row['file_extension'] !== ''
            && FileTypeService::isPrimaryMediaExtension($row['file_extension']);
    }
}
