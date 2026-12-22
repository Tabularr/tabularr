<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Files\FileExtension;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Web\Http\Request;

/**
 * The file an open page asks about, once a run or a media manager replaced it.
 *
 * A page names a file by the ID it opened with, and a replaced file's ID belongs to the version that
 * left. A route that shows the file as it is now, or acts on it, passes its request through here, so the
 * page goes on with the version that took the place: a dialog opened on the file, the form that dialog
 * sends, and a run started on the files of a page. {@see LiveFileFinder} finds that one by the library's
 * record of the replacement, never by a name.
 *
 * A route that shows an old version on purpose, as File History, Compare, and a copy in the trash do,
 * keeps the ID it was given, and so does a stream that plays, because it goes on with the copy of the
 * file it opened, and a request about a run's own file, because the run names the file it worked on.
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
        return $this->replacementOf($mediaFileId)->id ?? $mediaFileId;
    }

    private function replacementOf(int $mediaFileId): ?MediaFile
    {
        if ($mediaFileId < 1) {
            return null;
        }
        // Where the database did not answer, the route reads the file it was asked for and says so itself.
        $line = $this->files->currentOf($mediaFileId)->log($this->resultHandler, __METHOD__);
        $versions = $line->isSuccess() ? $line->getValue() : [];

        return $versions === [] ? null : $versions[count($versions) - 1];
    }

    /**
     * An Edit Tracks plan with each replaced file of it named as the live version, whose tracks the
     * plan's own checks then compare with the tracks the page showed. `opened` names the ID the page
     * knows each such file by.
     *
     * @param array<string, mixed> $plan
     * @return array{plan: array<string, mixed>, opened: array<int, int>}
     */
    public function planned(array $plan): array
    {
        $entries = $plan['entries'] ?? null;
        $opened = [];
        if (!is_array($entries)) {
            return ['plan' => $plan, 'opened' => $opened];
        }
        foreach ($entries as $at => $entry) {
            $sent = is_array($entry) ? Cast::toInt($entry['media_file_id'] ?? 0) : 0;
            $now = $this->replacementOf($sent);
            if (is_array($entry) && $now !== null) {
                $opened[$now->id] = $sent;
                $entries[$at] = ['media_file_id' => $now->id, 'path' => $now->filePath, 'container' => strtolower(FileExtension::of($now->filePath))] + $entry;
            }
        }

        return ['plan' => ['entries' => $entries] + $plan, 'opened' => $opened];
    }

    /**
     * What a page is told about its files, with each under the ID the page opened it with: the rows
     * that name a file, and the lists kept by one.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, int> $opened
     * @return list<array<string, mixed>>
     */
    public static function asOpened(array $rows, array $opened): array
    {
        return array_map(static fn(array $row): array => isset($opened[Cast::toInt($row['media_file_id'] ?? 0)])
            ? ['media_file_id' => $opened[Cast::toInt($row['media_file_id'])]] + $row
            : $row, $rows);
    }

    /**
     * @template T
     * @param array<int, T> $byFile
     * @param array<int, int> $opened
     * @return array<int, T>
     */
    public static function byOpened(array $byFile, array $opened): array
    {
        $kept = [];
        foreach ($byFile as $fileId => $value) {
            $kept[$opened[$fileId] ?? $fileId] = $value;
        }

        return $kept;
    }

    /** The request with the live version's ID in its address. */
    public function routed(Request $request, string $parameter = 'mediaFileId'): Request
    {
        $sent = $request->getIntRoute($parameter);
        $now = $this->idOf($sent);

        return $now === $sent ? $request : $request->withRouteParams([$parameter => (string) $now] + $request->getRouteParams());
    }

    /**
     * The request with the live version of each file its query names in `$key`, as a dialog that a
     * page opens on its selection sends them. The IDs stay as they are while the library has them all.
     */
    public function selected(Request $request, string $key = 'file_ids'): Request
    {
        $live = $this->liveOf(Cast::toPositiveIntList($request->getQueryParam($key, [])));

        return $live === null ? $request : $request->withQueryIds($key, $live);
    }

    /**
     * The request with the live version of each file its body names in `$key`, as a dialog sends the
     * files it shows when a person saves it, and a launch the files a person chose.
     */
    public function posted(Request $request, string $key = 'file_ids'): Request
    {
        $live = $this->liveOf(Cast::toPositiveIntList((array) $request->getBodyParam($key, [])));

        return $live === null ? $request : $request->withBodyIds($key, $live);
    }

    /**
     * The request with the live version of the one file it names in `$key`, in its body or else in its
     * query, as a dialog on one file sends it.
     */
    public function named(Request $request, string $key = 'file_id'): Request
    {
        $inBody = $request->getBodyParam($key) !== null;
        $sent = Cast::toInt($inBody ? $request->getBodyParam($key) : $request->getQueryParam($key, 0));
        $now = $this->idOf($sent);
        if ($now === $sent) {
            return $request;
        }

        return $inBody ? $request->withBodyIds($key, $now) : $request->withQueryIds($key, $now);
    }

    /**
     * The live version of each of `$sent`, in its order and each once, or null when the library has
     * them all live, so the request stays as it was.
     *
     * @param list<int> $sent
     * @return list<int>|null
     */
    private function liveOf(array $sent): ?array
    {
        $live = $sent === [] ? null : $this->paths->findLiveFilePathsByIds($sent)->log($this->resultHandler, __METHOD__);
        if ($live === null || $live->isFailure() || count($live->getValue()) === count(array_unique($sent))) {
            return null;
        }
        $known = $live->getValue();

        return array_values(array_unique(array_map(fn(int $id): int => isset($known[$id]) ? $id : $this->idOf($id), $sent)));
    }
}
