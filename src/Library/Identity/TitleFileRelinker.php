<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Library\Extensions\FileTypeService;

/**
 * Places each live file of a title again by the rules of its path's type now, which
 * {@see TitleKindFill} asks for when a title made under Other takes the kind Movie or Series.
 *
 * A file made under Other has the item the Other rules gave it, a `dedicated` item for a video
 * and the title's own item for a side file, and a scan resolves a file's item again only when
 * its title path changes. Without this a film would stay on its dedicated item while a subtitle
 * that came later took the title's item, and an episode would keep an item with no season or
 * episode that no media server's or Sonarr's episode attaches to.
 *
 * Each file is resolved as a scan resolves a new file, through
 * {@see MediaItemIdentityResolver::resolveItemIdForEntries()}, and its row moves to the item that
 * answers. A file that still reads as no episode keeps its line, and a side file keeps its own line
 * with what it holds placed again, because the file's own line is passed as the line it continues.
 * A file leaving a line takes the line's earlier versions along, because a line holds the versions
 * of one file, so its history stays one timeline, and the line stays with no file, because a scan
 * never deletes identity. Only rows of the database change: no file is moved,
 * no file row is written, and the file keeps its MediaInfo. The files that carry media go first,
 * so a subtitle finds the episode item its video was just given. See docs/MEDIA_IDENTITY.md "A
 * title's kind after its path's type changes".
 */
class TitleFileRelinker
{
    public function __construct(
        private readonly MediaIdentityRepository   $repository,
        private readonly MediaItemIdentityResolver $resolver,
    ) {}

    /**
     * Places the live files of title `$titleId`, whose path is `$titlePath`, again, and returns
     * how many file rows moved. A failure leaves the caller to roll back, so a later scan tries
     * the title again.
     *
     * @return Result<int>
     */
    public function relinkTitle(int $titleId, string $titlePath, string $now): Result
    {
        $files = $this->repository->findLiveFilesOfTitle($titleId);
        if ($files->isFailure()) {
            return $files;
        }
        $rows = $files->getValue();
        usort($rows, static fn(array $a, array $b): int => [self::carriesNoMedia($a['file_extension']), $a['file_path'], $a['id']]
            <=> [self::carriesNoMedia($b['file_extension']), $b['file_path'], $b['id']]);

        $moved = 0;
        foreach ($rows as $row) {
            [$mediaKind, $volumeNumber, $entryNumbers] = $this->resolver->parseFileEntries($row['file_path']);
            $itemId = $this->resolver->resolveItemIdForEntries(
                $titleId,
                $mediaKind,
                $volumeNumber,
                $entryNumbers,
                $now,
                $row['file_extension'],
                [],
                $row['file_path'],
                $titlePath,
                $row['media_item_id'],
            );
            if ($itemId < 1) {
                return Result::databaseFailure('No item could be resolved for ' . LogText::path($row['file_path']) . ', so the files of its title were left where they were.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if ($itemId === $row['media_item_id']) {
                continue;
            }
            $written = $this->repository->moveFileToItem($row['id'], $row['media_item_id'], $itemId, true);
            if ($written->isFailure()) {
                return $written;
            }
            $moved += $written->getValue();
        }

        return Result::successWithInt($moved);
    }

    /** Whether a file of this extension carries no media of its own, as a subtitle or a poster does. */
    private static function carriesNoMedia(string $fileExtension): bool
    {
        return $fileExtension !== '' && !FileTypeService::isPrimaryMediaExtension($fileExtension);
    }
}
