<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Library\Extensions\FileTypeService;
use App\Library\Scanner\FilmFileRoleParser;

/**
 * Moves a film extra's key to its video's new path once a rename or a move kept the item.
 *
 * The key is how an extra's sidecars and a returning extra find the item, so it follows the
 * video. A task's move and the scan's rename both call it with the new row. A sidecar never
 * moves the key, and neither does a path that no longer reads as an extra. A key another extra
 * of the title holds stays with that extra. See docs/MEDIA_IDENTITY.md.
 */
class FilmExtraKeyFollower
{
    public function __construct(
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly FilmFileRoleParser      $filmFileRoleParser,
        private readonly LoggerInterface         $logger,
    ) {}

    /** Points the key of the extra item holding $mediaFileId at $filePath, the row's new path. */
    public function follow(int $mediaFileId, string $filePath, string $now): void
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($mediaFileId < 1 || $extension === '' || !FileTypeService::isPrimaryMediaExtension($extension)) {
            return;
        }
        $found = $this->mediaIdentityRepository->findExtraKeyOfFile($mediaFileId);
        if ($found->isFailure()) {
            $this->logger->warning('Read no extra key for ' . LogText::path($filePath) . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
            return;
        }
        $extra = $found->getValue();
        if ($extra === null || !$this->filmFileRoleParser->parse($filePath, $extra['title_path'])->isExtra()) {
            return;
        }
        $key = $this->filmFileRoleParser->extraKey($filePath, $extra['title_path']);
        if ($key === $extra['extra_key']) {
            return;
        }

        $rekeyed = $this->mediaIdentityRepository->rekeyExtraItem($extra['media_item_id'], $key, $now);
        if ($rekeyed->isFailure()) {
            $this->logger->warning('Kept the old key of extra item ' . $extra['media_item_id'] . ': ' . $rekeyed->getMessage(), LogCategory::forClass(self::class));
            return;
        }
        $this->logger->verbose(
            $rekeyed->getValue()
                ? sprintf('Moved the key of extra item %d from %s to %s.', $extra['media_item_id'], $extra['extra_key'], $key)
                : sprintf('Kept the key %s of extra item %d, because another extra holds %s.', $extra['extra_key'], $extra['media_item_id'], $key),
            LogCategory::forClass(self::class),
        );
    }
}
