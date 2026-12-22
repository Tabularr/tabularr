<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Files\FileExtension;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\System\FileRestoreLauncher;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\IncludeSpec;
use App\Web\Api\V1\Http\JsonBody;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Idempotency\IdempotentRequests;
use App\Web\Api\V1\Queries\FileFilter;
use App\Web\Api\V1\Queries\FileQuery;
use App\Web\Api\V1\Queries\FileRecord;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Queries\LibraryQuery;
use App\Web\Api\V1\Queries\TitleQuery;
use App\Web\Api\V1\Resources\FileHistoryResource;
use App\Web\Api\V1\Resources\FileResource;
use App\Web\Api\V1\Resources\MediaInfoResource;
use App\Web\Api\V1\Search\SearchRules;
use App\Web\Api\V1\V1Auth;
use App\Web\Api\V1\V1Caller;
use App\Web\Http\MimeTypes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\FileTrashLauncher;

/**
 * `/api/v1/files`: file versions, their MediaInfo and their history, a title's files, and
 * trashing and restoring a version.
 *
 * A file id names one version. See {@see FileRecord}.
 */
final class FileController
{
    public const array FILTERS = ['state', 'libraryKey', 'titleId', 'itemId', 'extension'];

    public const array TITLE_FILTERS = ['state', 'extension'];

    public const array SORTS = ['id', 'path', 'name', 'sizeBytes', 'modifiedAt', 'createdAt'];

    public const array INCLUDES = ['release'];

    /** The fields `POST /api/v1/files/{id}/trash` takes, the Delete dialog's two boxes. */
    private const array TRASH_FIELDS = ['askConnectionsToRescan', 'unmonitorInMediaManager'];

    public function __construct(
        private readonly V1Auth $auth,
        private readonly IdempotentRequests $idempotency,
        private readonly FileQuery $files,
        private readonly TitleQuery $titles,
        private readonly LibraryQuery $libraries,
        private readonly MediaInfoRepository $mediaInfo,
        private readonly FileHistoryRepository $history,
        private readonly CallerPathTranslator $paths,
        private readonly FileTrashLauncher $fileTrashLauncher,
        private readonly FileRestoreLauncher $fileRestoreLauncher,
        private readonly V1JobAnswer $jobAnswer,
        private readonly SearchRules $searchRules,
        private readonly MediaFileRepository $mediaFiles,
        private readonly PlayableFileLocator $playableFiles,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/files`, with `library:read`. */
    public function index(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, self::FILTERS, self::SORTS, 'id', self::INCLUDES);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $libraryId = $this->libraryIdOf($request->getStringQueryOrNull('libraryKey'));
        $titleId = QueryParameters::positiveInt($request, 'titleId');
        $itemId = QueryParameters::positiveInt($request, 'itemId');
        foreach ([$libraryId, $titleId, $itemId] as $value) {
            if ($value instanceof Problem) {
                return V1Responder::problem($request, $value);
            }
        }
        \assert(!$libraryId instanceof Problem && !$titleId instanceof Problem && !$itemId instanceof Problem);

        return $this->listing($request, $caller, $collection, $libraryId, $titleId, $itemId);
    }

    /** `GET /api/v1/titles/{id}/files`, with `library:read`. */
    public function titleFiles(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, self::TITLE_FILTERS, self::SORTS, 'id', self::INCLUDES);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $titleId = $this->titleId($request);
        if ($titleId instanceof Response) {
            return $titleId;
        }

        return $this->listing($request, $caller, $collection, null, $titleId, null);
    }

    /** `GET /api/v1/titles/{id}/history`, with `library:read`: every version of the title's files, newest first. */
    public function titleHistory(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $titleId = $this->titleId($request);
        if ($titleId instanceof Response) {
            return $titleId;
        }
        $order = KeysetOrder::build(new SortSpec([['field' => 'id', 'descending' => true]]), FileQuery::SORT_EXPRESSIONS, 'f.id', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->files->page(new FileFilter(FileFilter::STATE_ALL, titleId: $titleId), $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'title history');
        }
        $path = $this->paths->toCaller($caller->token);

        return V1Read::collection($request, $collection, $page->getValue(), static fn(array $entry): array => FileResource::toArray($entry['record'], $path));
    }

    /** `GET /api/v1/files/{id}`, with `library:read`. */
    public function show(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $include = $this->singleInclude($request, []);
        if ($include instanceof Problem) {
            return V1Responder::problem($request, $include);
        }
        $file = $this->findFile($request);
        if ($file instanceof Response) {
            return $file;
        }

        return $this->single($request, $caller, $file, $include);
    }

    /** `GET /api/v1/files/lookup?path=`, with `library:read`: the live version at a path, in the caller's view. */
    public function lookup(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $include = $this->singleInclude($request, ['path']);
        if ($include instanceof Problem) {
            return V1Responder::problem($request, $include);
        }
        $path = $request->getStringQueryOrNull('path');
        if ($path === null) {
            return V1Responder::problem($request, Problem::invalidField('path', 'required', 'path names the file to look up.'));
        }
        $serverPath = PathNormalizer::normalize($this->paths->toServer([$path], $caller->token)[0]);
        $file = $this->files->findLiveByPath($serverPath)->log($this->resultHandler, __METHOD__);
        if ($file->isFailure()) {
            return V1Read::failed($request, 'file');
        }
        $record = $file->getValue();
        if ($record === null) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, 'No live file is indexed at this path.'));
        }

        return $this->single($request, $caller, $record, $include);
    }

    /** `GET /api/v1/files/{id}/mediainfo`, with `library:read`. */
    public function mediainfo(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $file = $this->findFile($request);
        if ($file instanceof Response) {
            return $file;
        }
        $record = $this->mediaInfo->findRecordByMediaFileId($file->id)->log($this->resultHandler, __METHOD__);
        if ($record->isFailure()) {
            return V1Read::failed($request, 'MediaInfo');
        }
        $mediaInfo = $record->getValue();
        if ($mediaInfo === null) {
            return V1Responder::problem($request, new Problem(ErrorCode::NotFound, sprintf('File %d has no MediaInfo yet.', $file->id)));
        }

        return V1Responder::data($request, MediaInfoResource::toArray($file->id, $mediaInfo));
    }

    /** `GET /api/v1/files/{id}/history`, with `library:read`. */
    public function history(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $file = $this->findFile($request);
        if ($file instanceof Response) {
            return $file;
        }
        $history = $this->history->fetchFileHistoryByMediaFileId($file->id)->log($this->resultHandler, __METHOD__);
        if ($history->isFailure()) {
            return V1Read::failed($request, 'file history');
        }

        return V1Responder::data($request, FileHistoryResource::toArray($history->getValue(), $this->paths->toCaller($caller->token)));
    }

    /**
     * A page of file versions with the collection's filters.
     */
    private function listing(Request $request, V1Caller $caller, CollectionRequest $collection, ?int $libraryId, ?int $titleId, ?int $itemId): Response
    {
        $state = QueryParameters::oneOf($request, 'state', FileFilter::STATES) ?? FileFilter::STATE_LIVE;
        if ($state instanceof Problem) {
            return V1Responder::problem($request, $state);
        }
        \assert($collection->sort !== null);
        if ($state !== FileFilter::STATE_LIVE && ($collection->sort->terms[0]['field'] !== 'id' || count($collection->sort->terms) > 1)) {
            return V1Responder::problem($request, Problem::invalidField('sort', 'unsupported', 'Deleted and all file versions sort by ID alone.'));
        }
        $order = KeysetOrder::build($collection->sort, FileQuery::SORT_EXPRESSIONS, 'f.id', $collection->page->after, FileQuery::ID_AGAINST);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $filter = new FileFilter($state, $libraryId, $titleId, $itemId, $request->getStringQueryOrNull('extension'));
        $page = $this->files->page($filter, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'files');
        }

        return $this->page($request, $caller, $collection, $page->getValue());
    }

    /**
     * `POST /api/v1/files/search`, with `library:read`: the live files a condition tree or a
     * filter preset matches, paged as `GET /files` pages.
     */
    public function search(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:read');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], self::SORTS, 'id', self::INCLUDES);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $body = JsonBody::fromRequest($request, SearchRules::FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $match = $this->searchRules->match($body, $caller);
        if ($match instanceof Problem) {
            return V1Responder::problem($request, $match);
        }
        $foreign = SearchRules::foreignCursor($collection->page->after, $match);
        if ($foreign !== null) {
            return V1Responder::problem($request, $foreign);
        }
        \assert($collection->sort !== null);
        $after = $collection->page->after;
        $order = KeysetOrder::build($collection->sort, FileQuery::SORT_EXPRESSIONS, 'f.id', $after, FileQuery::ID_AGAINST);
        $matchOrder = KeysetOrder::build($collection->sort, FileQuery::MATCH_SORT_EXPRESSIONS, 'mf.id', $after, FileQuery::ID_AGAINST);
        if ($order instanceof Problem || $matchOrder instanceof Problem) {
            return V1Responder::problem($request, $order instanceof Problem ? $order : $matchOrder);
        }

        $page = $this->files->searchPage($match->state(), $matchOrder, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'search');
        }
        $entries = array_map(static function (array $entry) use ($match): array {
            $entry['keyset'][SearchRules::CURSOR_KEY] = $match->fingerprint;
            return $entry;
        }, $page->getValue());

        return $this->page($request, $caller, $collection, $entries, $match->warnings);
    }

    /**
     * A page of files with the releases the request includes.
     *
     * @param list<array{record: FileRecord, keyset: array<string, scalar|null>}> $entries
     * @param list<string> $warnings
     */
    private function page(Request $request, V1Caller $caller, CollectionRequest $collection, array $entries, array $warnings = []): Response
    {
        $releases = null;
        if ($collection->include->has('release')) {
            $ids = array_map(static fn(array $entry): int => $entry['record']->id, $entries);
            $releaseResult = $this->files->releasesOf($ids)->log($this->resultHandler, __METHOD__);
            if ($releaseResult->isFailure()) {
                return V1Read::failed($request, 'releases');
            }
            $releases = $releaseResult->getValue();
        }
        $path = $this->paths->toCaller($caller->token);

        return V1Read::collection(
            $request,
            $collection,
            $entries,
            static fn(array $entry): array => FileResource::toArray($entry['record'], $path, $releases !== null, $releases[$entry['record']->id] ?? null),
            warnings: $warnings,
        );
    }

    /**
     * `POST /api/v1/files/{id}/trash`, with `library:write`: Move to Trash for the live
     * version, the job the media page's Move to Trash queues. It answers the queued job.
     *
     * An ended version is refused, because its path may hold its successor now.
     */
    public function trash(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->trashOnce($request, $caller));
    }

    /** The work of {@see trash()}, which runs once per `Idempotency-Key`. */
    private function trashOnce(Request $request, V1Caller $caller): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::optionalFromRequest($request, self::TRASH_FIELDS);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $fields = new BodyFields($body);
        $askConnections = $fields->bool('askConnectionsToRescan') ?? false;
        $unmonitor = $fields->bool('unmonitorInMediaManager') ?? false;
        $problem = $fields->problem();
        if ($problem !== null) {
            return V1Responder::problem($request, $problem);
        }
        $file = $this->findFile($request);
        if ($file instanceof Response) {
            return $file;
        }
        if ($file->deletedAt !== null) {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, sprintf(
                'Version %d ended as %s, so it is not on disk to trash. GET /files?itemId=%s lists the live version.',
                $file->id,
                $file->deletedReason ?? 'deleted',
                $file->itemId === null ? '' : (string) $file->itemId,
            )));
        }

        $launched = $this->fileTrashLauncher->launch(
            [$file->id],
            $askConnections,
            $unmonitor,
            LibraryController::TRIGGER_SOURCE,
        );

        return $this->jobAnswer->launched($request, $launched);
    }

    /**
     * `POST /api/v1/files/{id}/restore`, with `library:write`: queues Restore File Version, which puts
     * an ended version back on disk and makes it the live one. It answers the queued job.
     *
     * The live version is refused here, because the job could only fail on it.
     */
    public function restore(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'library:write');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }

        return $this->idempotency->run($request, $caller, fn(): Response => $this->restoreOnce($request));
    }

    /** The work of {@see restore()}, which runs once per `Idempotency-Key`. */
    private function restoreOnce(Request $request): Response
    {
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $body = JsonBody::optionalFromRequest($request, []);
        if ($body instanceof Problem) {
            return V1Responder::problem($request, $body);
        }
        $file = $this->findFile($request);
        if ($file instanceof Response) {
            return $file;
        }
        if ($file->deletedAt === null) {
            return V1Responder::problem($request, new Problem(ErrorCode::Conflict, sprintf('Version %d is the live file, so there is nothing to restore.', $file->id)));
        }

        $launched = $this->fileRestoreLauncher->launch(
            $file->id,
            $file->path,
            LibraryController::TRIGGER_SOURCE,
        );

        return $this->jobAnswer->launched($request, $launched);
    }

    private function single(Request $request, V1Caller $caller, FileRecord $file, IncludeSpec $include): Response
    {
        $release = null;
        if ($include->has('release')) {
            $releaseResult = $this->files->releasesOf([$file->id])->log($this->resultHandler, __METHOD__);
            if ($releaseResult->isFailure()) {
                return V1Read::failed($request, 'release');
            }
            $release = $releaseResult->getValue()[$file->id] ?? null;
        }

        return V1Responder::data($request, FileResource::toArray($file, $this->paths->toCaller($caller->token), $include->has('release'), $release));
    }

    /**
     * The include of a single file, refusing any query parameter but `include` and `$others`.
     *
     * @param list<string> $others
     */
    private function singleInclude(Request $request, array $others): IncludeSpec|Problem
    {
        $unknown = QueryParameters::refuseUnknown($request, [...$others, 'include']);
        if ($unknown !== null) {
            return $unknown;
        }

        return IncludeSpec::fromRequest($request, self::INCLUDES);
    }

    /**
     * `GET /api/v1/files/{id}/content`, with `files:download`: the version's bytes, whole or
     * the one range `Range` names, under the file's name.
     *
     * A live version is read where it lives, and an ended one from its trashed copy, through
     * the checks the UI's player passes. A version with no bytes left answers `404`.
     */
    public function content(Request $request): Response
    {
        $caller = $this->auth->authorize($request, 'files:download');
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $unknown = QueryParameters::refuseUnknown($request, []);
        if ($unknown !== null) {
            return V1Responder::problem($request, $unknown);
        }
        $id = $request->getStrictRouteId();
        $read = $id === null ? null : $this->mediaFiles->findFileById($id)->log($this->resultHandler, __METHOD__);
        if ($read?->isFailure() === true) {
            return V1Read::failed($request, 'file');
        }
        $file = $read?->getValue();
        if ($file === null) {
            return V1Read::notFound($request, 'file', $id);
        }
        // The locator logs why it refused and answers in the UI's shape, so only its status
        // is read here.
        $located = $this->playableFiles->locateFile($file, '[v1] file content');
        if ($located instanceof Response) {
            return V1Responder::problem($request, match ($located->getStatusCode()) {
                403 => new Problem(ErrorCode::Forbidden, 'The file lies outside every library folder.'),
                404 => new Problem(ErrorCode::NotFound, sprintf('The bytes of file %d are no longer on disk.', $file->id)),
                503 => new Problem(ErrorCode::Unavailable, sprintf('The drive that holds file %d is not answering. Try again once it is up.', $file->id)),
                default => new Problem(ErrorCode::InternalError, 'The file could not be opened. The log names the request ID.'),
            });
        }
        $extension = strtolower(ltrim($file->fileExtension !== '' ? $file->fileExtension : FileExtension::of($file->filePath), '.'));

        return V1Responder::file($request, $located, MimeTypes::forExtension($extension), $file->filename);
    }

    /** The row id of the library a `libraryKey` filter names, null for none, or the problem for a key no library has. */
    private function libraryIdOf(?string $key): int|Problem|null
    {
        if ($key === null) {
            return null;
        }
        $found = $this->libraries->findByKey($key)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The libraries could not be read. The log names the request ID.');
        }

        return $found->getValue()->id ?? Problem::invalidField('libraryKey', 'unknown_value', sprintf('No library has the key %s.', $key));
    }

    /** The file the route names, or the response that says why there is none. */
    private function findFile(Request $request): FileRecord|Response
    {
        $id = $request->getStrictRouteId();
        $file = $id === null ? null : $this->files->find($id)->log($this->resultHandler, __METHOD__);
        if ($file?->isFailure() === true) {
            return V1Read::failed($request, 'file');
        }

        return $file?->getValue() ?? V1Read::notFound($request, 'file', $id);
    }

    /** The id of the title the route names, or the response that says why there is none. */
    private function titleId(Request $request): int|Response
    {
        $id = $request->getStrictRouteId();
        $title = $id === null ? null : $this->titles->find($id)->log($this->resultHandler, __METHOD__);
        if ($title?->isFailure() === true) {
            return V1Read::failed($request, 'title');
        }
        $record = $title?->getValue();

        return $record === null ? V1Read::notFound($request, 'title', $id) : $record->id;
    }
}
