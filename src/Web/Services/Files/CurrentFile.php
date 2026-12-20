<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileRepository;
use App\Web\Http\Request;

/**
 * The file an open page asks about, once a run or a media manager replaced it.
 *
 * A page names a file by the ID it opened with, and a replaced file's ID belongs to the version that
 * left. A route that shows the file as it is now passes its request through here, so the page goes on
 * with the version that took the place. {@see LiveFileFinder} finds that one by the library's record of
 * the replacement, never by a name.
 *
 * A route that shows an old version on purpose, as File History, Compare, and a copy in the trash do,
 * keeps the ID it was given, and so does a stream that plays, because it goes on with the copy of the
 * file it opened.
 */
final readonly class CurrentFile
{
    public function __construct(
        private LiveFileFinder      $files,
        private MediaFileRepository $paths,
        private ResultHandler       $resultHandler,
    ) {}

    /** The ID of the live version, or `$mediaFileId` itself when it is live or nothing took its place. */
    public function idOf(int $mediaFileId): int
    {
        if ($mediaFileId < 1) {
            return $mediaFileId;
        }
        // Where the database did not answer, the route reads the file it was asked for and says so itself.
        $line = $this->files->currentOf($mediaFileId)->log($this->resultHandler, __METHOD__);
        $versions = $line->isSuccess() ? $line->getValue() : [];

        return $versions === [] ? $mediaFileId : $versions[count($versions) - 1]->id;
    }

    /** The request with the live version's ID in its address. */
    public function routed(Request $request, string $parameter = 'mediaFileId'): Request
    {
        $sent = $request->getIntRoute($parameter);
        $now = $this->idOf($sent);

        return $now === $sent ? $request : $request->withRouteParams([$parameter => (string) $now] + $request->getRouteParams());
    }

    /**
     * The request with the live version of each file its query names in `file_ids`, as a dialog that a
     * page opens on its selection sends them. The IDs stay as they are while the library has them all.
     */
    public function selected(Request $request): Request
    {
        $sent = Cast::toPositiveIntList($request->getQueryParam('file_ids', []));
        $live = $sent === [] ? null : $this->paths->findLiveFilePathsByIds($sent)->log($this->resultHandler, __METHOD__);
        if ($live === null || $live->isFailure() || count($live->getValue()) === count(array_unique($sent))) {
            return $request;
        }
        $known = $live->getValue();

        return $request->withQueryList('file_ids', array_values(array_unique(array_map(fn(int $id): int => isset($known[$id]) ? $id : $this->idOf($id), $sent))));
    }
}
