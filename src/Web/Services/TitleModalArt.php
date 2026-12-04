<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Web\Presenters\ModalArt;

/**
 * The artwork header of a dialog about one title, read for the title or for its folder.
 *
 * Every dialog whose subject is exactly one title asks here, and draws its plain header on null.
 */
readonly class TitleModalArt
{
    public function __construct(
        private MediaTableService $mediaTableService,
        private MediaIdentityRepository $identityRepository,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The header of one title, or null when the title could not be read or has no artwork.
     *
     * @param string $name The title's name where the caller has it, else the stored one.
     * @param list<string> $facts What follows the year on the line under the name.
     */
    public function forTitle(int $titleId, string $name = '', array $facts = []): ?ModalArt
    {
        if ($titleId < 1) {
            return null;
        }
        $artwork = $this->mediaTableService->fetchTitleArtwork($titleId)->log($this->resultHandler, __METHOD__);
        if ($artwork->isFailure()) {
            return null;
        }
        $row = $artwork->getValue();

        return ModalArt::fromArtwork($row, $name !== '' ? $name : Cast::toString($row['title'] ?? ''), $facts);
    }

    /**
     * The header of the title whose own folder this is, or null for any other folder.
     *
     * @param list<string> $facts What follows the year on the line under the name.
     */
    public function forFolder(string $folder, array $facts = []): ?ModalArt
    {
        $read = $this->identityRepository->findTitleByPath(PathNormalizer::normalize($folder))->log($this->resultHandler, __METHOD__);
        $title = $read->isSuccess() ? $read->getValue() : null;

        return $title === null ? null : $this->forTitle(Cast::toInt($title['id'] ?? 0), facts: $facts);
    }
}
