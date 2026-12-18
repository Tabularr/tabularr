<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Library\Extensions\FileTypeService;
use App\Library\Scanner\FilmFileRoleParser;

/**
 * Moves a film extra's key to its video's new path once a rename or a move kept the line.
 *
 * The key is how an extra's sidecars and a returning extra find the extra, so it follows the
 * video. A task's move and the scan's rename both call it with the new row. A sidecar never
 * moves the key, and neither does a path that no longer reads as an extra. A video renamed to a
 * key another extra of the title holds joins that extra, and a copy renamed away from another copy
 * takes an extra of its own, as {@see MediaIdentityRepository::followExtraKey()} says. See
 * docs/MEDIA_IDENTITY.md "Film extras".
 */
class FilmExtraKeyFollower
{
    public function __construct(
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly FilmFileRoleParser      $filmFileRoleParser,
        private readonly LoggerInterface         $logger,
    ) {}

    /** Points the line of the extra holding $mediaFileId at the extra of $filePath, the row's new path. */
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

        $followed = $this->mediaIdentityRepository->followExtraKey($extra['media_item_id'], $key, $now);
        if ($followed->isFailure()) {
            $this->logger->warning('Kept the old key of extra item ' . $extra['media_item_id'] . ': ' . $followed->getMessage(), LogCategory::forClass(self::class));
            return;
        }
        $this->logger->verbose(match ($followed->getValue()) {
            'rekeyed' => sprintf('Moved the key of extra item %d from %s to %s.', $extra['media_item_id'], $extra['extra_key'], $key),
            'joined'  => sprintf('Extra item %d joined the extra %s, which another file of the title holds.', $extra['media_item_id'], $key),
            'own'     => sprintf('Extra item %d took a new extra %s, because another copy keeps %s.', $extra['media_item_id'], $key, $extra['extra_key']),
            default   => sprintf('Extra item %d has the key %s already.', $extra['media_item_id'], $key),
        }, LogCategory::forClass(self::class));
    }
}
