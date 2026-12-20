<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Library\Files\MediaFileLifecycleRepository;

/**
 * Places each live file of a title again by the rules of its path's type now, which
 * {@see TitleKindFill} asks for when a title made under Other takes the kind Movie or Series.
 *
 * A file made under Other has the line the Other rules gave it, which links no episode, and a scan
 * resolves a file's line again only when its title path changes. Without this an episode would
 * keep a line with no season or episode that no media server's or Sonarr's episode attaches to,
 * and a subtitle would name no video. A film keeps its line, because a film's line links no
 * episode either.
 *
 * Each file is resolved as a scan resolves a file, through
 * {@see MediaItemIdentityResolver::resolveItemIdForEntries()}, with its own row, so its line goes
 * along to the place its path gives it now and its history stays one timeline. A file that still reads
 * as no episode keeps its line as it is. Only rows of the identity change: no file is moved, and the
 * file keeps its MediaInfo. The files that carry media go first, so a subtitle finds the line its
 * video was just given. See docs/MEDIA_IDENTITY.md "A title's kind after its path's type changes".
 */
class TitleFileRelinker
{
    public function __construct(
        private readonly MediaIdentityRepository      $repository,
        private readonly MediaItemIdentityResolver    $resolver,
        private readonly MediaFileLifecycleRepository $files,
    ) {}

    /**
     * Places the live files of title `$titleId`, whose path is `$titlePath`, again, and returns
     * how many files it placed. A failure leaves the caller to roll back, so a later scan tries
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
                $row['id'],
            );
            if ($itemId < 1) {
                return Result::databaseFailure('No item could be resolved for ' . LogText::path($row['file_path']) . ', so the files of its title were left where they were.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $written = $itemId === $row['media_item_id'] ? null : $this->files->relinkMediaFileItem($row['id'], $itemId);
            if ($written?->isFailure() === true) {
                return Result::databaseFailure($written->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithInt(count($rows));
    }

    /** Whether a file of this extension carries no media of its own, as a subtitle or a poster does. */
    private static function carriesNoMedia(string $fileExtension): bool
    {
        return $fileExtension !== '' && !FileTypeService::isPrimaryMediaExtension($fileExtension);
    }
}
