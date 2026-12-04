<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;

/**
 * Whether an unchanged file of several episodes sits on its first episode alone, so the scan
 * moves it onto every episode its name gives.
 *
 * A name is read once, when the scan first finds the file, and the range pattern read only
 * `S01E04-E05` as two episodes before it read every style Sonarr writes. A file named
 * `S01E04E05`, `S01E04-05`, or `S01E04-S01E05` therefore sits on episode 4 alone, and episode 5
 * shows no file. The classifier asks this about each file it would pass over as unchanged, and
 * such a file is relinked, which keeps its row and its history. See docs/MEDIA_IDENTITY.md "A
 * file of several episodes".
 *
 * Only the item that holds the name's first episode and no other is taken for that earlier
 * reading, so a file that Plex or a person placed elsewhere stays there, and a file that moved
 * once is not asked about again. A name with no second episode token costs one match and no
 * query, which is every name of a library that holds no such files.
 */
class EpisodeSpanCheck
{
    /**
     * A second episode right after an `SxxExx` token, in any of the links the default range
     * pattern reads. Only a name that holds one is parsed and its item read.
     */
    private const string SECOND_EPISODE = '/S\d{1,4}E\d{1,4}(?:-?E\d|\s*-\s*S\d{1,4}E\d|[._ ]S\d{1,4}E\d|-\d)/i';

    public function __construct(
        private readonly MediaTypeClassifier     $mediaTypeClassifier,
        private readonly MediaKindEntryParsers   $mediaKindEntryParsers,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly ResultHandler           $resultHandler,
    ) {}

    /**
     * Whether the name of the file at `$filePath` may give a second episode, which one match
     * answers with no query, so a caller asks this before it reads the file's row.
     */
    public function mayNameSeveralEpisodes(string $filePath): bool
    {
        return preg_match(self::SECOND_EPISODE, basename($filePath)) === 1;
    }

    /**
     * Whether the live file `$mediaFileId` at `$filePath` names several episodes and its item
     * holds only the first of them. A read the database does not answer says no, so the file
     * keeps its place and the next scan asks again.
     */
    public function sitsOnItsFirstEpisodeAlone(string $filePath, int $mediaFileId): bool
    {
        if ($mediaFileId < 1 || !$this->mayNameSeveralEpisodes($filePath)) {
            return false;
        }
        $kind = $this->mediaTypeClassifier->getMediaKind($filePath);
        if ($kind !== MediaKind::Series) {
            return false;
        }
        // Quiet, because the scan said any refused range when it read the name on finding the
        // file, and this asks again on every scan of an unchanged file.
        $episodes = $this->mediaKindEntryParsers->parse($kind, $filePath, true)->entryNumbers;
        if (count($episodes) < 2) {
            return false;
        }

        $stored = $this->mediaIdentityRepository->findMediaEntriesForFile($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return false;
        }
        $entries = $stored->getValue();

        return count($entries) === 1 && $entries[0]['number'] === $episodes[0];
    }
}
